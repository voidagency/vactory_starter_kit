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

/**
 * Makes confidential the OAuth clients that have a secret (Redmine #72406).
 *
 * Simple_oauth 6 (league/oauth2-server 9) handles the secret of a client by
 * its confidential flag. A client that has a secret is made confidential: its
 * secret is checked, and client credentials are open to it, as with
 * simple_oauth 5. A client without secret, or with an empty one, stays public.
 */
function vactory_decoupled_post_update_confidential_clients_with_secret() {
  $password = \Drupal::service('password');
  $labels = [];
  foreach (\Drupal::entityTypeManager()->getStorage('consumer')->loadMultiple() as $consumer) {
    if (!$consumer->hasField('confidential') || !$consumer->hasField('secret') || $consumer->get('confidential')->value) {
      continue;
    }
    $secret = $consumer->get('secret');
    if ($secret->isEmpty() || $password->check('', $secret->value)) {
      continue;
    }
    $consumer->set('confidential', TRUE)->save();
    $labels[] = $consumer->label();
  }
  if (!$labels) {
    return t('No public OAuth client with a secret.');
  }
  \Drupal::logger('vactory_decoupled')->notice('OAuth clients made confidential, their secret is checked again: @labels.', ['@labels' => implode(', ', $labels)]);
  return t('OAuth clients made confidential, their secret is checked again: @labels.', ['@labels' => implode(', ', $labels)]);
}
