<?php

namespace Drupal\vactory_decoupled;

use Drupal\Core\Site\Settings;

/**
 * Entity types that the API no longer exposes by default.
 *
 * Redmine #73265.
 *
 * JSON:API publishes every entity type, configuration included. These ones
 * belong to the back office (mail, translation providers, keys, OAuth clients,
 * migrations, webforms, backups) and no front reads them through JSON:API:
 * the front gets its webforms from the dynamic field and logs in through
 * /oauth/token.
 * Marked internal, they have no JSON:API resource.
 *
 * The module closes other resources with jsonapi_extras config. It is not
 * enough for these: they come from modules a site may enable later, the config
 * is not created on existing sites, and jsonapi_cross_bundles keeps the
 * collection of all the bundles of a type when each bundle is closed. It does
 * respect the internal flag of the entity type.
 *
 * A site that reads one of them through the API gives it back in settings.php:
 * @code
 * $settings['vactory_decoupled_public_entity_types'] = ['webform'];
 * @endcode
 */
class InternalEntityTypes {

  /**
   * Entity types of the back office.
   */
  const TYPES = [
    // Mail transports and policies.
    'mailer_transport',
    'mailer_policy',
    // Translation providers.
    'tmgmt_translator',
    // Keys, OAuth clients and their tokens.
    'api_key',
    'consumer',
    'key',
    'oauth2_token',
    // Migrations.
    'migration',
    'migration_group',
    // Webforms and their submissions.
    'webform',
    'webform_submission',
    // Destinations, sources, schedules and settings of backup_migrate.
    'backup_migrate_destination',
    'backup_migrate_schedule',
    'backup_migrate_settings',
    'backup_migrate_source',
  ];

  /**
   * Marks these entity types internal, except the ones a site gives back.
   *
   * A type that an enabled REST resource of core serves (config
   * rest.resource.entity.<type>) stays exposed: the routes of the resource
   * need it. A warning says so, once per rebuild of the entity types.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface[] $entity_types
   *   The entity types, from hook_entity_type_alter().
   */
  public static function close(array &$entity_types): void {
    $public = Settings::get('vactory_decoupled_public_entity_types', []);
    $rest = array_diff(array_intersect(self::TYPES, self::restEntityTypes()), $public);
    foreach (array_diff(self::TYPES, $public, $rest) as $id) {
      if (isset($entity_types[$id])) {
        $entity_types[$id]->set('internal', TRUE);
      }
    }
    foreach (array_intersect($rest, array_keys($entity_types)) as $id) {
      self::warn($id);
    }
  }

  /**
   * Returns the entity types served by an enabled REST resource of core.
   *
   * Read from the config storage: the entity type manager is being built.
   *
   * @return string[]
   *   The entity type IDs.
   */
  protected static function restEntityTypes(): array {
    if (!\Drupal::hasService('config.storage')) {
      return [];
    }
    $storage = \Drupal::service('config.storage');
    $types = [];
    foreach ($storage->readMultiple($storage->listAll('rest.resource.entity.')) as $config) {
      $plugin_id = $config['plugin_id'] ?? '';
      if (!empty($config['status']) && str_starts_with($plugin_id, 'entity:')) {
        $types[] = substr($plugin_id, strlen('entity:'));
      }
    }
    return $types;
  }

  /**
   * Logs that a type stays exposed because of its REST resource.
   */
  protected static function warn(string $id): void {
    if (!\Drupal::hasService('logger.factory')) {
      return;
    }
    \Drupal::logger('vactory_decoupled')->warning('The entity type @type stays exposed by the API while the REST resource rest.resource.entity.@type is enabled. Disable the resource, or add @type to $settings[\'vactory_decoupled_public_entity_types\'] (Redmine #73265).', ['@type' => $id]);
  }

}
