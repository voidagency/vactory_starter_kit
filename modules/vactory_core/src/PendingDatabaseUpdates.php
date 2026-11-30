<?php

namespace Drupal\vactory_core;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Update\UpdateRegistry;

/**
 * Database updates waiting for "drush updatedb".
 *
 * Same detection as the status report of Drupal: the hook_update_N() and the
 * hook_post_update_NAME() functions not run yet. The result is cached until
 * the next cache rebuild ("drush updatedb" and "drush cr" clear it), and
 * for one hour at most.
 *
 * Redmine #71720.
 */
class PendingDatabaseUpdates {

  /**
   * Cache id of the pending updates.
   */
  const CACHE_ID = 'vactory_core:pending_database_updates';

  /**
   * Cache tag of the pending updates, also on the rendered message.
   */
  const CACHE_TAG = 'vactory_core_pending_database_updates';

  /**
   * Lifetime of the result, in seconds.
   *
   * A deployment that adds an update without "drush cr" is seen at the
   * latest after this delay.
   */
  const MAX_AGE = 3600;

  /**
   * The cache backend.
   *
   * @var \Drupal\Core\Cache\CacheBackendInterface
   */
  protected $cache;

  /**
   * The post update registry.
   *
   * @var \Drupal\Core\Update\UpdateRegistry
   */
  protected $postUpdateRegistry;

  /**
   * The Drupal root.
   *
   * @var string
   */
  protected $root;

  /**
   * Constructs the pending database updates service.
   */
  public function __construct(CacheBackendInterface $cache, UpdateRegistry $post_update_registry, string $root) {
    $this->cache = $cache;
    $this->postUpdateRegistry = $post_update_registry;
    $this->root = $root;
  }

  /**
   * Returns the number of pending updates, keyed by module.
   *
   * @return int[]
   *   Number of pending updates per module, sorted by module name. Empty when
   *   the database is up to date.
   */
  public function byModule(): array {
    $cached = $this->cache->get(self::CACHE_ID);
    if ($cached !== FALSE) {
      return $cached->data;
    }
    $pending = $this->compute();
    $this->cache->set(self::CACHE_ID, $pending, time() + self::MAX_AGE, [self::CACHE_TAG]);
    return $pending;
  }

  /**
   * Returns the total number of pending updates.
   */
  public function count(): int {
    return array_sum($this->byModule());
  }

  /**
   * Forgets the cached result.
   */
  public function reset(): void {
    Cache::invalidateTags([self::CACHE_TAG]);
  }

  /**
   * Computes the pending updates.
   *
   * @return int[]
   *   Number of pending updates per module.
   */
  protected function compute(): array {
    require_once $this->root . '/core/includes/install.inc';
    require_once $this->root . '/core/includes/update.inc';
    drupal_load_updates();

    $pending = [];
    foreach (update_get_update_list() as $module => $info) {
      $count = count($info['pending'] ?? []);
      if ($count > 0) {
        $pending[$module] = $count;
      }
    }
    foreach ($this->postUpdateRegistry->getPendingUpdateInformation() as $module => $info) {
      $count = count($info['pending'] ?? []);
      if ($count > 0) {
        $pending[$module] = ($pending[$module] ?? 0) + $count;
      }
    }
    ksort($pending);
    return $pending;
  }

}
