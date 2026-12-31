<?php

namespace Drupal\vactory_starter_kit;

use Drupal\Core\Field\FieldPurger;
use Drupal\Core\Site\Settings;

/**
 * Purges the data of deleted fields, in Drupal 10.3+ and 11.
 *
 * Does what the cron of core does for deleted fields: field_cron() in
 * Drupal 10, which no longer exists in Drupal 11.4 (the purge moved to the
 * FieldPurger service, field_purge_batch() is deprecated). Modules of the
 * profile call it on uninstall (Redmine #72284), and the profile purges the
 * base fields of an uninstalled module after core deleted them (Redmine
 * #72291).
 *
 * In the profile, not in vactory_core: the modules that call it do not
 * depend on vactory_core, and the installation profile is always installed
 * when its modules are.
 *
 * @internal
 */
final class DeletedFieldDataPurger {

  /**
   * Purges one batch of deleted field data, like the cron of core.
   *
   * @param string|null $field_storage_unique_id
   *   (optional) Limit the purge to a specific field storage.
   */
  public static function purgeBatch(?string $field_storage_unique_id = NULL): void {
    $batch_size = \Drupal::config('field.settings')->get('purge_batch_size')
      ?: Settings::get('field_purge_batch_size', 50);
    if (\Drupal::hasService(FieldPurger::class)) {
      \Drupal::service(FieldPurger::class)->purgeBatch((int) $batch_size, $field_storage_unique_id);
      return;
    }
    // Drupal 10: field.module loads field.purge.inc; load it in case.
    \Drupal::moduleHandler()->loadInclude('field', 'inc', 'field.purge');
    if (function_exists('field_purge_batch')) {
      field_purge_batch($batch_size, $field_storage_unique_id);
    }
  }

  /**
   * Purges all deleted field data of the given modules.
   *
   * Core deletes the base fields of a module after its hook_uninstall(), so
   * a purge called in hook_uninstall() never touches them. Called from
   * hook_modules_uninstalled(), after the deletion, it purges them before
   * the next cron, so that the module can be installed again (Redmine
   * #72291).
   *
   * @param string[] $modules
   *   The uninstalled modules.
   */
  public static function purgeDeletedFieldsOfModules(array $modules): void {
    $repository = \Drupal::service('entity_field.deleted_fields_repository');
    $entity_type_manager = \Drupal::entityTypeManager();
    foreach ($repository->getFieldStorageDefinitions() as $storage) {
      if (!in_array($storage->getProvider(), $modules, TRUE)) {
        continue;
      }
      // A field of an entity type that no longer exists cannot be purged.
      if (!$entity_type_manager->hasDefinition($storage->getTargetEntityTypeId())) {
        continue;
      }
      $unique_id = $storage->getUniqueStorageIdentifier();
      // Purge the data of the storage, in batches, until it is gone. Bounded:
      // the next cron purges what is left.
      for ($i = 0; $i < 1000 && isset($repository->getFieldStorageDefinitions()[$unique_id]); $i++) {
        self::purgeBatch($unique_id);
      }
    }
  }

}
