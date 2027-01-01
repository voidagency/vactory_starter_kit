<?php

namespace Drupal\vactory_core\Services;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Url;

/**
 * Single-use tokens of the OPcache reset route (Redmine #73647).
 *
 * A token is drawn at random and given once, to the caller (the Drush
 * command). Only its fingerprint (HMAC keyed by the hash salt of the site)
 * and its expiry are kept in State. The first request that presents it
 * deletes it, whether it has expired or not. Several tokens may wait at
 * once: one per server of a deployment, or one before and one after the
 * switch of the release.
 */
class OpcacheResetTokens {

  /**
   * State key of the pending tokens: fingerprint and expiry of each.
   */
  public const STATE_KEY = 'vactory_core.opcache_reset_tokens';

  /**
   * Lifetime of a token, in seconds.
   */
  public const LIFETIME = 300;

  /**
   * Most tokens kept at once; the oldest are dropped beyond.
   */
  private const MAX_PENDING = 20;

  /**
   * Random bytes of a token.
   */
  private const BYTES = 32;

  /**
   * Constructs an OpcacheResetTokens object.
   */
  public function __construct(
    private readonly StateInterface $state,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Draws a new token and keeps its fingerprint.
   *
   * @return string
   *   The token: 43 characters, URL-safe base64.
   */
  public function generate(): string {
    $token = rtrim(strtr(base64_encode(random_bytes(self::BYTES)), '+/', '-_'), '=');
    $pending = $this->pending();
    $pending[] = [
      'hash' => $this->fingerprint($token),
      'expires' => $this->time->getCurrentTime() + self::LIFETIME,
    ];
    $this->state->set(self::STATE_KEY, array_slice($pending, -self::MAX_PENDING));
    return $token;
  }

  /**
   * Checks a token and deletes it.
   *
   * @return bool
   *   TRUE if the token was pending and has not expired.
   */
  public function consume(string $token): bool {
    $hash = $this->fingerprint($token);
    $now = $this->time->getCurrentTime();
    $valid = FALSE;
    $pending = $this->pending();
    $kept = [];
    foreach ($pending as $entry) {
      if (hash_equals($entry['hash'], $hash)) {
        $valid = $entry['expires'] >= $now;
        continue;
      }
      if ($entry['expires'] >= $now) {
        $kept[] = $entry;
      }
    }
    // Written only when a token was used or has expired.
    if ($kept !== $pending) {
      $this->state->set(self::STATE_KEY, $kept);
    }
    return $valid;
  }

  /**
   * Returns the path of the route for a token, without host nor prefix.
   */
  public function path(string $token): string {
    return Url::fromRoute('vactory_core.opcache_reset', ['token' => $token], ['path_processing' => FALSE])->toString();
  }

  /**
   * Returns the pending tokens, as stored.
   *
   * @return array[]
   *   Each with "hash" and "expires".
   */
  private function pending(): array {
    // Written by another process (Drush): read it again.
    $this->state->resetCache();
    $pending = $this->state->get(self::STATE_KEY, []);
    return is_array($pending) ? array_values(array_filter($pending, static fn ($entry) => is_array($entry) && isset($entry['hash'], $entry['expires']))) : [];
  }

  /**
   * Fingerprint of a token, keyed by the hash salt of the site.
   */
  private function fingerprint(string $token): string {
    return hash_hmac('sha256', 'vactory_core.opcache_reset:' . $token, Settings::getHashSalt());
  }

}
