<?php

/**
 * @file
 * Hooks provided by the vactory_core module.
 */

/**
 * @addtogroup hooks
 * @{
 */

/**
 * Alters the fields of a user account that everyone can read.
 *
 * The other fields are read by the account itself and by the accounts that
 * administer users. The list can also be extended in settings.php with
 * $settings['vactory_core_public_user_fields'].
 *
 * @param string[] $fields
 *   Names of the public fields of a user account.
 *
 * @see \Drupal\vactory_core\Access\UserFieldAccess
 */
function hook_vactory_core_public_user_fields_alter(array &$fields) {
  $fields[] = 'field_job_title';
}

/**
 * @} End of "addtogroup hooks".
 */
