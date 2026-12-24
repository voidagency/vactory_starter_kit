<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\MemoryCache\MemoryCache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Site\Settings;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * A relationship to a webform, read by a front, and the setting of the site.
 *
 * Redmine #73265: webform is one of the entity types that JSON:API no longer
 * exposes by default. JSON:API leaves out a relationship whose targets are all
 * internal: the relationship stays in the answer with empty data, so its
 * target and its meta are gone. A front that reads one (relationships,
 * include) needs the site to give webform back with
 * $settings['vactory_decoupled_public_entity_types'].
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalWebformRelationshipTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'field',
    'file',
    'filter',
    'jsonapi',
    'jsonapi_extras',
    'path',
    'path_alias',
    'serialization',
    'system',
    'taxonomy',
    'text',
    'user',
    'webform',
  ];

  /**
   * The term that holds the relationship.
   */
  private Term $term;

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
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('webform', ['webform']);
    // The config of the Webform module brings a "contact" webform.
    $this->installConfig(['filter', 'jsonapi', 'jsonapi_extras', 'user', 'webform']);
    Vocabulary::create(['vid' => 'tags', 'name' => 'Tags'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_form',
      'entity_type' => 'taxonomy_term',
      'type' => 'webform',
      'settings' => ['target_type' => 'webform'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_form',
      'entity_type' => 'taxonomy_term',
      'bundle' => 'tags',
    ])->save();
    $this->term = Term::create(['vid' => 'tags', 'name' => 'Term', 'field_form' => 'contact']);
    $this->term->save();
    $this->setUpCurrentUser([], ['access content', 'access any webform configuration']);
  }

  /**
   * Without the internal flag, the front reads the relationship.
   */
  public function testRelationshipWithoutClosure(): void {
    $this->assertSame('contact', $this->relationship()['data']['meta']['drupal_internal__target_id'] ?? NULL);
  }

  /**
   * With it, the relationship has no data left: no target, no meta.
   */
  public function testRelationshipLeftOut(): void {
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $relationship = $this->relationship();
    $this->assertArrayHasKey('data', $relationship);
    $this->assertNull($relationship['data']);
  }

  /**
   * A site that gives webform back gets the relationship back.
   */
  public function testSiteGivesWebformBack(): void {
    new Settings(Settings::getAll() + ['vactory_decoupled_public_entity_types' => ['webform']]);
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $this->assertSame('contact', $this->relationship()['data']['meta']['drupal_internal__target_id'] ?? NULL);
  }

  /**
   * Requests the term as a front does, returns the relationship to the form.
   */
  private function relationship(): array {
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('router.builder')->rebuild();
    $prefix = $this->config('jsonapi_extras.settings')->get('path_prefix');
    $request = Request::create("/$prefix/taxonomy_term/tags/" . $this->term->uuid(), 'GET', [
      'fields' => ['taxonomy_term--tags' => 'name,field_form'],
    ], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $document = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame('Term', $document['data']['attributes']['name']);
    $this->assertArrayHasKey('field_form', $document['data']['relationships']);
    return $document['data']['relationships']['field_form'];
  }

}
