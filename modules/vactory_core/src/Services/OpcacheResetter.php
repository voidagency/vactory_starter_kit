<?php

namespace Drupal\vactory_core\Services;

/**
 * Resets OPcache in the PHP process that runs it.
 *
 * Called from a web request, it resets the OPcache of the PHP-FPM pool that
 * serves the site; from Drush, only that of the CLI (Redmine #73647).
 */
class OpcacheResetter {

  /**
   * OPcache was reset.
   */
  public const OK = 'ok';

  /**
   * OPcache is not loaded, or not enabled in this process.
   */
  public const ABSENT = 'absent';

  /**
   * OPcache refused the reset (opcache.restrict_api).
   */
  public const REFUSED = 'refused';

  /**
   * Resets OPcache.
   *
   * @return string
   *   One of self::OK, self::ABSENT, self::REFUSED.
   */
  public function reset(): string {
    if (!$this->isEnabled()) {
      return self::ABSENT;
    }
    return $this->callReset() ? self::OK : self::REFUSED;
  }

  /**
   * Whether OPcache is loaded and enabled in this process.
   */
  protected function isEnabled(): bool {
    if (!function_exists('opcache_reset') || !$this->iniFlag('opcache.enable')) {
      return FALSE;
    }
    return PHP_SAPI !== 'cli' || $this->iniFlag('opcache.enable_cli');
  }

  /**
   * Calls opcache_reset().
   *
   * @return bool
   *   FALSE when opcache.restrict_api does not allow the script.
   */
  protected function callReset(): bool {
    // With opcache.restrict_api, PHP warns and returns FALSE: the answer says
    // "refused", the warning would only add a line to the log.
    return @opcache_reset();
  }

  /**
   * Reads a boolean PHP setting.
   */
  private function iniFlag(string $name): bool {
    return filter_var(ini_get($name), FILTER_VALIDATE_BOOLEAN);
  }

}
