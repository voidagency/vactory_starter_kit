<?php

namespace Drupal\vactory_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;

/**
 * Reading the fields of a user account.
 *
 * Only the public fields stay readable by everyone. The other fields are read
 * by the account itself and by the accounts that administer users.
 *
 * The public fields can be extended in settings.php:
 * @code
 * $settings['vactory_core_public_user_fields'] = ['field_job_title'];
 * @endcode
 * or by hook_vactory_core_public_user_fields_alter().
 *
 * Redmine #71786.
 */
class UserFieldAccess {

  /**
   * Fields of an account readable by everyone who can see the account.
   */
  const PUBLIC_FIELDS = [
    'uid',
    'uuid',
    'langcode',
    'default_langcode',
    'name',
    'user_picture',
    'path',
    'metatag',
    'field_first_name',
    'field_last_name',
    'field_about_the_author',
  ];

  /**
   * Returns the names of the public fields of an account.
   *
   * @return string[]
   *   The field names.
   */
  public static function publicFields(): array {
    // Computed once per request: the access check runs for each field of
    // each account of a listing or a JSON:API response.
    $fields = &drupal_static(__METHOD__);
    if ($fields === NULL) {
      $fields = array_merge(self::PUBLIC_FIELDS, (array) Settings::get('vactory_core_public_user_fields', []));
      \Drupal::moduleHandler()->alter('vactory_core_public_user_fields', $fields);
      $fields = array_values(array_unique($fields));
    }
    return $fields;
  }

  /**
   * Field access for the "view" operation on a user account.
   *
   * @see vactory_core_entity_field_access()
   */
  public static function check(string $operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    if ($operation !== 'view'
      || $field_definition->getTargetEntityTypeId() !== 'user'
      || in_array($field_definition->getName(), self::publicFields(), TRUE)) {
      return AccessResult::neutral();
    }
    if ($account->hasPermission('administer users')) {
      return AccessResult::neutral()->cachePerPermissions();
    }
    return self::checkOwner($account, $items);
  }

  /**
   * Access to a field that is not public, for a non-administrator.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account that reads the field.
   * @param \Drupal\Core\Field\FieldItemListInterface|null $items
   *   The field values, NULL when they are not known.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Neutral for the account itself, forbidden for the other accounts.
   */
  protected static function checkOwner(AccountInterface $account, ?FieldItemListInterface $items): AccessResultInterface {
    // Without values (a views column, for example), the account is unknown:
    // each value is checked again with its account when it is rendered.
    if ($items === NULL) {
      return AccessResult::neutral();
    }
    $owner_id = $items->getEntity()->id();
    if ($account->isAuthenticated() && $owner_id !== NULL && (int) $owner_id === (int) $account->id()) {
      return AccessResult::neutral()->cachePerUser();
    }
    return AccessResult::forbidden('Only the account itself and user administrators read this field.')
      ->cachePerPermissions()
      ->cachePerUser();
  }

}
