<?php

namespace Drupal\Tests\vactory_decoupled_webform\Kernel;

use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\webform\Entity\Webform;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * The front keeps its webforms when the API does not expose the type.
 *
 * Redmine #73265: webform is one of the entity types that JSON:API no longer
 * exposes by default. The front gets the elements of a webform from the dynamic
 * field, through the normalizer of this module, and posts to the routes of the
 * profile: neither goes through JSON:API.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalWebformTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'file_entity',
    'image',
    'filter',
    'text',
    'path_alias',
    'captcha',
    'recaptcha',
    'serialization',
    'rest',
    'jsonapi',
    'jsonapi_extras',
    'webform',
    'vactory_private_files_decoupled',
    'vactory_decoupled_webform',
    'vactory_decoupled_internal_types_test',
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
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('file_entity', ['file_metadata']);
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'filter', 'jsonapi_extras', 'webform']);
    // The JSON:API resource of webforms and the upload resource of a site. The
    // module is found in the profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installConfig(['vactory_decoupled_webform']);
    $this->config('jsonapi_extras.settings')->set('path_prefix', 'api')->save();
    $this->setUpCurrentUser([], [], TRUE);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The dynamic field still receives the elements of the webform.
   */
  public function testNormalizerGivesElements(): void {
    $this->assertTrue($this->container->get('entity_type.manager')->getDefinition('webform')->isInternal());
    Webform::create([
      'id' => 'internal_type',
      'title' => 'Internal type',
      'elements' => [
        'message' => ['#type' => 'textfield', '#title' => 'Message', '#required' => TRUE],
      ],
    ])->save();
    $elements = $this->container->get('vactory.webform.normalizer')->normalize('internal_type');
    $this->assertSame('Message', $elements['message']['label']);
    $this->assertTrue($elements['message']['validation']['required']);
  }

  /**
   * The routes of the profile stay, the JSON:API resource of webforms goes.
   */
  public function testRoutes(): void {
    $provider = $this->container->get('router.route_provider');
    $routes = [
      '/_webform' => 'vactory_decoupled_webform.webform_submit',
      '/_webform/captcha_math/contact' => 'vactory_decoupled_webform.generate_captcha_math',
      '/api/webform/private-files' => 'vactory_private_files_decoupled.files.webform',
      '/webform_rest/contact/upload/file' => 'rest.vactory_decoupled_webform_rest_file_upload.POST',
    ];
    foreach ($routes as $path => $name) {
      $found = $provider->getRouteCollectionForRequest(Request::create($path))->all();
      $this->assertArrayHasKey($name, $found, $path);
    }
    $found = $provider->getRouteCollectionForRequest(Request::create('/api/webform/webform'))->all();
    $this->assertSame([], array_filter(array_keys($found), fn ($name) => str_starts_with($name, 'jsonapi.')));
  }

}
