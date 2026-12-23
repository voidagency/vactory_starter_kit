<?php

namespace Drupal\vactory_sso;

/**
 * User fields the SSO attribute mapping never writes.
 *
 * They identify the account or decide its access: the account id and uuid,
 * the user name (unique, used by the login form), the password, the roles
 * and the blocked status. They are managed by Drupal and the site
 * administrators, not copied from the identity provider. The e-mail address
 * stays mappable: oauth_login_oauth2 finds the account by it.
 */
final class ProtectedUserFields {

  /**
   * Names of the protected user fields.
   */
  public const NAMES = ['uid', 'uuid', 'name', 'pass', 'roles', 'status'];

  /**
   * Whether the SSO mapping must not write the given user field.
   */
  public static function isProtected(string $field_name): bool {
    return in_array($field_name, self::NAMES, TRUE);
  }

}
