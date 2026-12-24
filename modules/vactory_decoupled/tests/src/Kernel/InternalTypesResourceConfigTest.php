<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\jsonapi_extras\Entity\JsonapiResourceConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resource configs of jsonapi_extras for types that become internal.
 *
 * Redmine #73265: sites keep jsonapi_extras resource configs, disabled or
 * not, for entity types that JSON:API no longer exposes by default. After the
 * types become internal, a cache rebuild goes through and the API answers.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalTypesResourceConfigTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'consumers',
    'file',
    'image',
    'jsonapi',
    'jsonapi_extras',
    'options',
    'path',
    'path_alias',
    'serialization',
    'simple_oauth',
    'system',
    'user',
    'webform',
  ];

  /**
   * Resource configs of a site: resource type and disabled flag.
   */
  const CONFIGS = [
    'webform--webform' => FALSE,
    'webform_submission--contact' => TRUE,
    'consumer--consumer' => TRUE,
    'oauth2_token--access_token' => TRUE,
    'oauth2_token--refresh_token' => FALSE,
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // As in InternalEntityTypesTest: the resource types of jsonapi_extras hold
    // services, that the memory cache of kernel tests cannot serialize.
    $container->register('cache.jsonapi_resource_types', MemoryCache::class)
      ->addArgument(new Reference('datetime.time'))
      ->addTag('cache_tags_invalidator');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test module is found in the profile, as on a site.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['jsonapi', 'jsonapi_extras', 'simple_oauth', 'user', 'webform']);
    $this->config('jsonapi_extras.settings')->set('path_prefix', 'api')->save();
    foreach (self::CONFIGS as $id => $disabled) {
      JsonapiResourceConfig::create([
        'id' => $id,
        'disabled' => $disabled,
        'path' => str_replace('--', '/', $id),
        'resourceType' => $id,
        'resourceFields' => [],
      ])->save();
    }
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * Before: the enabled configs give a resource.
   */
  public function testBefore(): void {
    $links = $this->entryPointLinks();
    $this->assertArrayHasKey('webform--webform', $links);
    $this->assertArrayHasKey('oauth2_token--refresh_token', $links);
  }

  /**
   * After: the cache rebuild goes through, the API answers without them.
   */
  public function testAfterTypesBecomeInternal(): void {
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $links = $this->entryPointLinks();
    foreach (array_keys(self::CONFIGS) as $id) {
      $this->assertArrayNotHasKey($id, $links, $id);
    }
    $this->assertArrayHasKey('user--user', $links);
    $this->assertSame(404, $this->get('/api/webform/webform')->getStatusCode());
  }

  /**
   * Rebuilds as drush cr does, then returns the links of the entry point.
   */
  private function entryPointLinks(): array {
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    Cache::invalidateTags(['jsonapi_resource_types']);
    $this->container->get('router.builder')->rebuild();
    $response = $this->get('/api');
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE)['links'];
  }

  /**
   * Sends a JSON:API GET request.
   */
  private function get(string $path) {
    $request = Request::create($path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    return $this->container->get('http_kernel')->handle($request);
  }

}
