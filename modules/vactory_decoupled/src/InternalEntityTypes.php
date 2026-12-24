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
 * migrations, webforms) and no front reads them through JSON:API: the front
 * gets its webforms from the dynamic field and logs in through /oauth/token.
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
  ];

  /**
   * Marks these entity types internal, except the ones a site gives back.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface[] $entity_types
   *   The entity types, from hook_entity_type_alter().
   */
  public static function close(array &$entity_types): void {
    $public = Settings::get('vactory_decoupled_public_entity_types', []);
    foreach (array_diff(self::TYPES, $public) as $id) {
      if (isset($entity_types[$id])) {
        $entity_types[$id]->set('internal', TRUE);
      }
    }
  }

}
