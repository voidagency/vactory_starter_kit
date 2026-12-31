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

/**
 * Revokes the tokens of the accounts the password grant now refuses.
 *
 * Since Redmine #73600, an account with a role excluded from the login by the
 * API, or asked for a second factor by tfa, gets no token with its password
 * alone. Tokens issued before, and their refresh tokens, are deleted: such an
 * account logs in again on the front, through the back-office login and its
 * second factor. Other accounts keep their tokens.
 */
function vactory_decoupled_post_update_revoke_password_refused_tokens() {
  $policy = \Drupal::service('vactory_decoupled.password_login_policy');
  $token_storage = \Drupal::entityTypeManager()->getStorage('oauth2_token');
  $rows = $token_storage->getAggregateQuery()
    ->accessCheck(FALSE)
    ->exists('auth_user_id')
    ->groupBy('auth_user_id')
    ->execute();
  $uids = array_filter(array_column($rows, 'auth_user_id'));
  $refused = [];
  foreach (\Drupal::entityTypeManager()->getStorage('user')->loadMultiple($uids) as $account) {
    if ($policy->refusal($account) !== NULL) {
      $refused[] = $account->id();
    }
  }
  $deleted = 0;
  if ($refused) {
    $ids = $token_storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('auth_user_id', $refused, 'IN')
      ->execute();
    foreach (array_chunk($ids, 100) as $chunk) {
      $token_storage->delete($token_storage->loadMultiple($chunk));
    }
    $deleted = count($ids);
  }
  return t('Tokens revoked for @accounts account(s) the password grant refuses: @tokens.', [
    '@accounts' => count($refused),
    '@tokens' => $deleted,
  ]);
}
