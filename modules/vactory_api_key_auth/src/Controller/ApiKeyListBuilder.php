<?php

namespace Drupal\vactory_api_key_auth\Controller;

use Drupal\Core\Config\Entity\ConfigEntityListBuilder;
use Drupal\Core\Entity\EntityInterface;
use Drupal\vactory_api_key_auth\Entity\ApiKey;

/**
 * Provides a listing of Api key entities.
 */
class ApiKeyListBuilder extends ConfigEntityListBuilder {

  /**
   * {@inheritdoc}
   */
  public function buildHeader() {
    // phpcs:ignore -- Back-office label, translation context unchanged.
    $header['id'] = $this->t('Machine name');
    // phpcs:ignore -- Back-office label, translation context unchanged.
    $header['key'] = $this->t('API Key');
    // phpcs:ignore -- Back-office label, translation context unchanged.
    $header['user_uuid'] = $this->t('User UUID');

    return $header + parent::buildHeader();
  }

  /**
   * {@inheritdoc}
   */
  public function buildRow(EntityInterface $entity) {
    $row['id'] = $entity->id();
    // Only a fingerprint is stored: the key cannot be shown (Redmine #71760).
    // phpcs:ignore -- Back-office label, translation context unchanged.
    $hidden = $this->t('Hidden (only its fingerprint is stored)');
    // phpcs:ignore -- Back-office label, translation context unchanged.
    $in_clear = $this->t('Stored in clear: run the database updates');
    $row['key'] = ApiKey::isHashed($entity->key) ? $hidden : $in_clear;
    $row['user_uuid'] = $entity->user_uuid;

    return $row + parent::buildRow($entity);
  }

}
