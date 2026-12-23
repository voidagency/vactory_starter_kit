<?php

/**
 * @file
 * Post update functions for vactory_api_key_auth.
 */

use Drupal\vactory_api_key_auth\Entity\ApiKey;

/**
 * Stores a fingerprint of each API key instead of the key in clear.
 *
 * Clients keep sending the same keys. The next configuration export carries
 * only fingerprints (Redmine #71760).
 */
function vactory_api_key_auth_post_update_hash_api_keys() {
  $converted = [];
  foreach (\Drupal::entityTypeManager()->getStorage('api_key')->loadMultiple() as $api_key) {
    if (is_string($api_key->key) && $api_key->key !== '' && !ApiKey::isHashed($api_key->key)) {
      // ApiKey::preSave() stores the fingerprint.
      $api_key->save();
      $converted[] = $api_key->id();
    }
  }
  // phpcs:ignore -- drush updb message, translation context unchanged.
  $message = t('No API key stored in clear: nothing to do.');
  if ($converted) {
    $args = ['@count' => count($converted), '@ids' => implode(', ', $converted)];
    // phpcs:ignore -- drush updb message, translation context unchanged.
    $message = t('@count API key(s) now stored as a fingerprint: @ids. Clients keep the same keys. Export the configuration again if the project versions it.', $args);
  }
  return $message;
}
