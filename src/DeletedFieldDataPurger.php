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
 * profile call it on uninstall (Redmine #72284).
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
   */
  public static function purgeBatch(): void {
    $batch_size = \Drupal::config('field.settings')->get('purge_batch_size')
      ?: Settings::get('field_purge_batch_size', 50);
    if (\Drupal::hasService(FieldPurger::class)) {
      \Drupal::service(FieldPurger::class)->purgeBatch((int) $batch_size);
      return;
    }
    // Drupal 10: field.module loads field.purge.inc; load it in case.
    \Drupal::moduleHandler()->loadInclude('field', 'inc', 'field.purge');
    if (function_exists('field_purge_batch')) {
      field_purge_batch($batch_size);
    }
  }

}
