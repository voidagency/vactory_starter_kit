<?php

namespace Drupal\vactory_core_http_client_test;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryOverrideInterface;
use Drupal\Core\Config\StorageInterface;

/**
 * A config override that needs the entity type definitions.
 *
 * Like MailerConfigOverride of symfony_mailer.
 */
class EntityTypeConfigOverride implements ConfigFactoryOverrideInterface {

  /**
   * {@inheritdoc}
   */
  public function loadOverrides($names) {
    if (in_array('vactory_core.global_config', $names, TRUE)) {
      // Not injected: the config factory is built with its overrides, so the
      // entity type manager is fetched when overrides are loaded.
      // phpcs:ignore DrupalPractice.Objects.GlobalDrupal.GlobalDrupal
      \Drupal::entityTypeManager()->getDefinitions();
    }
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheSuffix() {
    return 'vactory_core_http_client_test';
  }

  /**
   * {@inheritdoc}
   */
  public function createConfigObject($name, $collection = StorageInterface::DEFAULT_COLLECTION) {
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheableMetadata($name) {
    return new CacheableMetadata();
  }

}
