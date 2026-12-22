<?php

namespace Drupal\vactory_api_key_auth\Entity;

use Drupal\Core\Config\Entity\ConfigEntityBase;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\vactory_api_key_auth\ApiKeyInterface;

/**
 * Defines the Api key entity.
 *
 * The "key" property holds a fingerprint of the key ("sha256:" and the
 * SHA-256 of the key), never the key itself: an export of the configuration
 * (drush cex, Features) carries no usable key. A key given in clear (form,
 * code, import of an older YAML) is turned into its fingerprint on save
 * (Redmine #71760).
 *
 * @ConfigEntityType(
 *   id = "api_key",
 *   label = @Translation("Api key"),
 *   handlers = {
 *     "list_builder" = "Drupal\vactory_api_key_auth\Controller\ApiKeyListBuilder",
 *     "form" = {
 *       "add" = "Drupal\vactory_api_key_auth\Form\ApiKeyForm",
 *       "edit" = "Drupal\vactory_api_key_auth\Form\ApiKeyForm",
 *       "delete" = "Drupal\vactory_api_key_auth\Form\ApiKeyDeleteConfirmForm",
 *     },
 *   },
 *   config_prefix = "api_key",
 *   admin_permission = "administer vactory_api_key_auth",
 *   entity_keys = {
 *     "id" = "id",
 *     "label" = "label",
 *     "uuid" = "uuid",
 *     "key" = "key"
 *   },
 *   links = {
 *     "collection" = "/admin/config/services/api_key",
 *     "edit-form" = "/admin/config/services/api_key/{api_key}/edit",
 *     "delete-form" = "/admin/config/services/api_key/{api_key}/delete",
 *   },
 *   config_export = {
 *     "id",
 *     "label",
 *     "key",
 *     "user_uuid",
 *   }
 * )
 */
class ApiKey extends ConfigEntityBase implements ApiKeyInterface {
  /**
   * The Api key ID.
   *
   * @var string
   */
  protected $id;

  /**
   * The Api key label.
   *
   * @var string
   */
  protected $label;

  /**
   * Fingerprint of the API key: "sha256:" and the SHA-256 of the key.
   *
   * Until 3.4.1 it held the key in clear; such a value is still accepted, and
   * deprecated (see ::matchesKey()).
   *
   * @var string
   */
  public $key;

  /**
   * The User UUID.
   *
   * @var string
   */
  public $user_uuid;

  /**
   * Prefix of a stored fingerprint.
   */
  public const HASH_PREFIX = 'sha256:';

  /**
   * Returns the fingerprint stored for a key.
   *
   * @param string $key
   *   The key, in clear.
   *
   * @return string
   *   "sha256:" and the SHA-256 of the key, in hexadecimal.
   */
  public static function hashKey(string $key): string {
    return static::HASH_PREFIX . hash('sha256', $key);
  }

  /**
   * Whether a stored value is a fingerprint, not a key in clear.
   *
   * A key typed in the form (42 characters at most) cannot take this form.
   *
   * @param mixed $stored
   *   The stored value.
   *
   * @return bool
   *   TRUE for a fingerprint.
   */
  public static function isHashed($stored): bool {
    return is_string($stored) && preg_match('/^sha256:[0-9a-f]{64}$/', $stored) === 1;
  }

  /**
   * Returns the API keys that match a key sent by a client.
   *
   * @param string $key
   *   The key sent by the client.
   *
   * @return static[]
   *   The matching API keys, keyed by ID; none for an empty key.
   */
  public static function loadMatching(string $key): array {
    if ($key === '') {
      return [];
    }
    $storage = \Drupal::entityTypeManager()->getStorage('api_key');
    return array_filter($storage->loadMultiple(), static fn ($api_key) => $api_key instanceof self && $api_key->matchesKey($key));
  }

  /**
   * Whether a key sent by a client is this API key.
   *
   * @param string $key
   *   The key sent by the client.
   *
   * @return bool
   *   TRUE when it matches.
   */
  public function matchesKey(string $key): bool {
    if ($key === '' || !is_string($this->key) || $this->key === '') {
      return FALSE;
    }
    if (static::isHashed($this->key)) {
      return hash_equals($this->key, static::hashKey($key));
    }
    // Key stored in clear by 3.4.1 or before: database updates not run yet,
    // or configuration written without the entity API.
    $matches = hash_equals($this->key, $key);
    if ($matches) {
      // phpcs:ignore Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat
      @trigger_error('An API key stored in clear in vactory_api_key_auth.api_key.* is deprecated in vactory_starter_kit:3.4.2 and is no longer accepted from vactory_starter_kit:3.6.0. Run the database updates or save the key again. See https://github.com/voidagency/vactory_starter_kit/pull/1215', E_USER_DEPRECATED);
      \Drupal::logger('vactory_api_key_auth')->warning('The API key %id is stored in clear: run the database updates (drush updb) or save the key again. Keys stored in clear are no longer accepted from vactory_starter_kit 3.6.0.', ['%id' => $this->id()]);
    }
    return $matches;
  }

  /**
   * {@inheritdoc}
   */
  public function preSave(EntityStorageInterface $storage) {
    parent::preSave($storage);
    // A key given in clear is stored as its fingerprint, imports included:
    // the next export no longer carries it.
    if (is_string($this->key) && $this->key !== '' && !static::isHashed($this->key)) {
      $this->key = static::hashKey($this->key);
    }
  }

}
