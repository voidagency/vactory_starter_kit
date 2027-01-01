<?php

namespace Drupal\vactory_core\Services;

use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Site\Settings;

/**
 * Single-use tokens of the OPcache reset route (Redmine #73647).
 *
 * A token is drawn at random and given once, to the caller (the Drush
 * command). Only its fingerprint (HMAC keyed by the hash salt of the site)
 * is kept, as the key of its own entry in an expirable key/value collection:
 * tokens drawn at the same time (several deployment hosts) do not share a
 * record. The entry expires after two minutes; the first request that
 * presents the token deletes it, under a lock, so that it passes once.
 */
class OpcacheResetTokens {

  /**
   * Expirable key/value collection of the pending tokens.
   */
  public const COLLECTION = 'vactory_core.opcache_reset';

  /**
   * Lifetime of a token, in seconds.
   *
   * The deployment script requests the route right after the Drush command
   * that draws the token.
   */
  public const LIFETIME = 120;

  /**
   * Form of a token: 32 random bytes, URL-safe base64 without padding.
   */
  public const PATTERN = '/^[A-Za-z0-9_-]{43}$/';

  /**
   * Random bytes of a token.
   */
  private const BYTES = 32;

  /**
   * The pending tokens, by fingerprint.
   */
  private readonly KeyValueStoreExpirableInterface $store;

  /**
   * Constructs an OpcacheResetTokens object.
   */
  public function __construct(
    KeyValueExpirableFactoryInterface $keyValueExpirable,
    private readonly LockBackendInterface $lock,
  ) {
    $this->store = $keyValueExpirable->get(self::COLLECTION);
  }

  /**
   * Draws a new token and keeps its fingerprint.
   *
   * @return string
   *   The token: 43 characters, URL-safe base64.
   */
  public function generate(): string {
    $token = rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    $this->store->setWithExpire($this->fingerprint($token), TRUE, self::LIFETIME);
    return $token;
  }

  /**
   * Checks a token and deletes it: TRUE once per pending token.
   *
   * A token of the wrong form, or not pending, is refused after one read:
   * nothing is written, no lock is taken.
   */
  public function consume(string $token): bool {
    if (!preg_match(self::PATTERN, $token)) {
      return FALSE;
    }
    $key = $this->fingerprint($token);
    if (!$this->store->has($key)) {
      return FALSE;
    }
    // Two requests with the same token: one only deletes it.
    $lock_name = self::COLLECTION . ':' . $key;
    if (!$this->lock->acquire($lock_name, 5)) {
      return FALSE;
    }
    try {
      $valid = $this->store->has($key);
      if ($valid) {
        $this->store->delete($key);
      }
    }
    finally {
      $this->lock->release($lock_name);
    }
    return $valid;
  }

  /**
   * Fingerprint of a token, keyed by the hash salt of the site.
   */
  private function fingerprint(string $token): string {
    return hash_hmac('sha256', self::COLLECTION . ':' . $token, Settings::getHashSalt());
  }

}
