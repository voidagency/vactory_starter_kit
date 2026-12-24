<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\rest\Entity\RestResourceConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A type served by an enabled REST resource of core stays exposed.
 *
 * Redmine #73265: the REST module gives no "entity:" resource for an internal
 * entity type, so an enabled resource on one of them would stop the rebuild of
 * the routes. Such a type stays exposed, with a warning in the log.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class InternalTypesRestResourceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'dblog',
    'file',
    'path_alias',
    'rest',
    'serialization',
    'system',
    'user',
    'webform',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test module is found in the profile, as on a site.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
  }

  /**
   * An enabled resource keeps its type exposed, and the routes build.
   */
  public function testEnabledResourceKeepsTypeExposed(): void {
    $this->createResource(TRUE);
    $this->closeTypes();
    $this->assertFalse($this->isInternal('webform_submission'));
    $this->assertTrue($this->isInternal('webform'));
    $route = $this->container->get('router.route_provider')->getRoutesByNames(['rest.entity.webform_submission.GET']);
    $this->assertCount(1, $route);
    $messages = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['variables'])
      ->condition('type', 'vactory_decoupled')
      ->execute()
      ->fetchCol();
    $types = array_map(fn ($variables) => unserialize($variables, ['allowed_classes' => FALSE])['@type'] ?? NULL, $messages);
    $this->assertContains('webform_submission', $types);
  }

  /**
   * A disabled resource does not keep its type exposed.
   */
  public function testDisabledResourceDoesNotKeepType(): void {
    $this->createResource(FALSE);
    $this->closeTypes();
    $this->assertTrue($this->isInternal('webform_submission'));
  }

  /**
   * Creates the REST resource of webform submissions.
   */
  private function createResource(bool $status): void {
    RestResourceConfig::create([
      'id' => 'entity.webform_submission',
      'plugin_id' => 'entity:webform_submission',
      'granularity' => RestResourceConfig::RESOURCE_GRANULARITY,
      'configuration' => [
        'methods' => ['GET'],
        'formats' => ['json'],
        'authentication' => ['cookie'],
      ],
      'status' => $status,
    ])->save();
  }

  /**
   * Enables the call of the profile, then rebuilds as drush cr does.
   */
  private function closeTypes(): void {
    $this->enableModules(['vactory_decoupled_internal_types_test']);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('plugin.manager.rest')->clearCachedDefinitions();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Whether an entity type is internal.
   */
  private function isInternal(string $id): bool {
    return $this->container->get('entity_type.manager')->getDefinition($id)->isInternal();
  }

}
