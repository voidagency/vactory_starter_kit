<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_starter_kit\DeletedFieldDataPurger;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Modules of the profile that purge deleted field data on uninstall.
 *
 * They called field_cron(), which no longer exists in Drupal 11.4: their
 * uninstall failed with "Call to undefined function field_cron()" (Redmine
 * #72284). They now purge through DeletedFieldDataPurger. Each test installs
 * the module, deletes a field that has data, uninstalls the module with the
 * module installer, and checks that the data of the deleted field is purged.
 * A module already installed on the site is left alone: the test is skipped.
 *
 * @group vactory_core
 */
class UninstallFieldPurgeTest extends ExistingSiteBase {

  /**
   * Purge batch size of the site, restored in tearDown().
   *
   * @var int|null
   */
  private ?int $purgeBatchSize = NULL;

  /**
   * Whether the test changed the purge batch size.
   *
   * @var bool
   */
  private bool $purgeBatchSizeChanged = FALSE;

  /**
   * Node type created by the test, deleted in tearDown().
   *
   * @var \Drupal\node\Entity\NodeType|null
   */
  private ?NodeType $nodeType = NULL;

  /**
   * Modules installed by the test and not uninstalled yet.
   *
   * @var string[]
   */
  private array $installed = [];

  /**
   * Uninstalling the module purges the data of deleted fields.
   *
   * @dataProvider modulesProvider
   */
  public function testUninstallPurgesDeletedFieldData(string $module): void {
    if ($this->container->get('module_handler')->moduleExists($module)) {
      $this->markTestSkipped("$module is installed on the site: not uninstalled by this test.");
    }
    $this->container->get('module_installer')->install([$module]);
    $this->installed[] = $module;
    $this->container = \Drupal::getContainer();

    $unique_id = $this->deleteFieldWithData();
    $this->assertArrayHasKey($unique_id, $this->deletedFieldStorages(), 'The deleted field waits for its purge.');
    // Fields deleted earlier on the site are purged in the same batch: make
    // it large enough to reach the field of the test.
    $this->setPurgeBatchSize(100000);

    $this->uninstall($module);

    $this->assertFalse($this->container->get('module_handler')->moduleExists($module), "$module is uninstalled.");
    $this->assertArrayNotHasKey($unique_id, $this->deletedFieldStorages(), 'The data of the deleted field is purged on uninstall.');
  }

  /**
   * Modules that purge deleted field data on uninstall.
   */
  public static function modulesProvider(): array {
    return [
      'vactory_content_package' => ['vactory_content_package'],
      'vactory_revisions' => ['vactory_revisions'],
      'vactory_taxonomy_results' => ['vactory_taxonomy_results'],
      'vactory_views_pretty_path' => ['vactory_views_pretty_path'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    try {
      foreach ($this->installed as $module) {
        $this->uninstall($module);
      }
    }
    finally {
      $this->installed = [];
      // The base fields of the module are deleted after its hook_uninstall():
      // purge them, as the cron would, so that the module can be installed
      // again (pretty_path: "already deleted and in the process of being
      // purged").
      DeletedFieldDataPurger::purgeBatch();
      if ($this->purgeBatchSizeChanged) {
        $this->setPurgeBatchSize($this->purgeBatchSize);
      }
      // Deletes the test nodes, then the node type.
      parent::tearDown();
      if ($this->nodeType !== NULL) {
        NodeType::load($this->nodeType->id())?->delete();
      }
    }
  }

  /**
   * Uninstalls a module installed by the test, like a site administrator.
   *
   * Content of the entity types of the module blocks its uninstall
   * (vactory_revision): it is deleted first, as the uninstall form asks.
   *
   * @param string $module
   *   The module.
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

  /**
   * Sets the purge batch size read by the cron of core.
   *
   * @param int|null $size
   *   The size, NULL to delete the field.settings config (Drupal 11.4 may
   *   have removed it: the field_purge_batch_size setting then applies).
   */
  private function setPurgeBatchSize(?int $size): void {
    $config = $this->container->get('config.factory')->getEditable('field.settings');
    if (!$this->purgeBatchSizeChanged) {
      $size_before = $config->get('purge_batch_size');
      $this->purgeBatchSize = $size_before === NULL ? NULL : (int) $size_before;
      $this->purgeBatchSizeChanged = TRUE;
    }
    if ($size === NULL) {
      $config->delete();
      return;
    }
    $config->set('purge_batch_size', $size)->save();
  }

  /**
   * Creates a field, a node that fills it, and deletes the field.
   *
   * @return string
   *   The unique storage identifier of the deleted field.
   */
  private function deleteFieldWithData(): string {
    $type = 'purge_' . strtolower($this->randomMachineName(8));
    $this->nodeType = NodeType::create(['type' => $type, 'name' => $type]);
    $this->nodeType->save();
    $field_name = 'field_' . $type;
    $storage = FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'node',
      'type' => 'string',
    ]);
    $storage->save();
    $field = FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $type,
    ]);
    $field->save();
    $this->createNode(['type' => $type, $field_name => 'Data to purge']);
    $field->delete();
    return $storage->getUniqueStorageIdentifier();
  }

  /**
   * Field storages deleted and not purged yet.
   *
   * @return \Drupal\Core\Field\FieldStorageDefinitionInterface[]
   *   Keyed by unique storage identifier.
   */
  private function deletedFieldStorages(): array {
    return $this->container->get('entity_field.deleted_fields_repository')->getFieldStorageDefinitions();
  }

}
