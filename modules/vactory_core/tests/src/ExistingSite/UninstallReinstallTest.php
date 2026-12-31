<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\vactory_starter_kit\DeletedFieldDataPurger;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Modules uninstall and install again without a cron in between.
 *
 * Core deletes the base fields of a module after its hook_uninstall(): their
 * data was purged only on the next cron, and installing the module again
 * before that cron failed with "The field pretty_path has already been
 * deleted and it is in the process of being purged" (Redmine #72291).
 *
 * @group vactory_core
 */
class UninstallReinstallTest extends ExistingSiteBase {

  /**
   * Modules installed by the test and not uninstalled yet.
   *
   * @var string[]
   */
  private array $installed = [];

  /**
   * Uninstalling purges the base fields of the module, without a cron.
   *
   * @dataProvider modulesProvider
   */
  public function testUninstallPurgesBaseFields(string $module, string $entity_type_id, string $field_name): void {
    $this->installModule($module);
    $this->uninstall($module);

    $deleted = $this->container->get('entity_field.deleted_fields_repository')->getFieldStorageDefinitions();
    $pending = array_filter($deleted, fn($storage) => $storage->getProvider() === $module);
    $this->assertSame([], array_keys($pending), "No base field of $module waits for the cron to be purged.");
  }

  /**
   * Uninstalling then installing again without cron succeeds.
   *
   * @dataProvider modulesProvider
   */
  public function testReinstallWithoutCron(string $module, string $entity_type_id, string $field_name): void {
    $this->installModule($module);
    $this->uninstall($module);
    $deleted = $this->container->get('entity_field.deleted_fields_repository')->getFieldStorageDefinitions();
    $pending = array_filter($deleted, fn($storage) => $storage->getProvider() === $module);
    $this->assertSame([], array_keys($pending), "No base field of $module waits for the cron to be purged.");
    $this->installModule($module);

    $this->assertTrue($this->container->get('module_handler')->moduleExists($module), "$module is installed again.");
    $definitions = $this->container->get('entity_field.manager')->getFieldStorageDefinitions($entity_type_id);
    $this->assertArrayHasKey($field_name, $definitions, "The field $field_name is installed again.");
  }

  /**
   * Uninstalling, running cron, then installing again succeeds.
   */
  public function testReinstallAfterCron(): void {
    $module = 'vactory_views_pretty_path';
    $this->installModule($module);
    $this->uninstall($module);
    $this->container->get('cron')->run();
    $this->installModule($module);

    $this->assertTrue($this->container->get('module_handler')->moduleExists($module), "$module is installed again.");
    $definitions = $this->container->get('entity_field.manager')->getFieldStorageDefinitions('taxonomy_term');
    $this->assertArrayHasKey('pretty_path', $definitions, 'The field pretty_path is installed again.');
  }

  /**
   * Modules that purge deleted field data on uninstall.
   */
  public static function modulesProvider(): array {
    return [
      'vactory_views_pretty_path' => ['vactory_views_pretty_path', 'taxonomy_term', 'pretty_path'],
      'vactory_content_package' => ['vactory_content_package', 'node', 'node_id'],
      'vactory_taxonomy_results' => ['vactory_taxonomy_results', 'taxonomy_term', 'results_count'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    try {
      foreach ($this->installed as $module) {
        if ($this->container->get('module_handler')->moduleExists($module)) {
          $this->uninstall($module);
        }
      }
    }
    finally {
      $this->installed = [];
      DeletedFieldDataPurger::purgeBatch();
      parent::tearDown();
    }
  }

  /**
   * Installs a module, skipping the test if it is already installed.
   */
  private function installModule(string $module): void {
    if ($this->container->get('module_handler')->moduleExists($module)) {
      $this->markTestSkipped("$module is installed on the site: not uninstalled by this test.");
    }
    $this->container->get('module_installer')->install([$module]);
    $this->installed[] = $module;
    $this->container = \Drupal::getContainer();
  }

  /**
   * Uninstalls a module installed by the test, like a site administrator.
   */
  private function uninstall(string $module): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    foreach ($entity_type_manager->getDefinitions() as $entity_type) {
      if ($entity_type->getProvider() === $module && $entity_type->entityClassImplements(ContentEntityInterface::class)) {
        $storage = $entity_type_manager->getStorage($entity_type->id());
        $storage->delete($storage->loadMultiple());
      }
    }
    $this->container->get('module_installer')->uninstall([$module]);
    $this->installed = array_values(array_diff($this->installed, [$module]));
    $this->container = \Drupal::getContainer();
  }

}
