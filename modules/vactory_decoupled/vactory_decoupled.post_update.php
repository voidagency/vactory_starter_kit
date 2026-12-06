<?php

/**
 * @file
 * Post update functions for vactory_decoupled.
 */

/**
 * Gives the password grant back to the clients (simple_oauth 6).
 *
 * Simple_oauth 6 lists the grants allowed per client (simple_oauth_update_8604
 * only adds the grants available then): existing clients get the password
 * grant they could use with simple_oauth 5.
 */
function vactory_decoupled_post_update_password_grant_on_clients() {
  \Drupal::moduleHandler()->loadInclude('vactory_decoupled', 'install');
  $updated = _vactory_decoupled_add_grant_types(['password']);
  return t('Password grant enabled on @count client(s).', ['@count' => $updated]);
}

/**
 * Gives back the "authenticated" scope to the user tokens (simple_oauth 6).
 *
 * See _vactory_decoupled_user_grant_scopes() (Redmine #72212).
 */
function vactory_decoupled_post_update_user_grant_scopes() {
  \Drupal::moduleHandler()->loadInclude('vactory_decoupled', 'install');
  $updated = _vactory_decoupled_user_grant_scopes();
  return t('Role scopes opened to the user grants: @count.', ['@count' => $updated]);
}
