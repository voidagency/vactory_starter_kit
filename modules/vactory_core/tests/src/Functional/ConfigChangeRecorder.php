<?php

namespace Drupal\Tests\vactory_core\Functional;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Language\LanguageManagerInterface;

/**
 * Config values changed by tests on an existing site, until they are restored.
 *
 * The values from before the test are kept for the whole PHPUnit process,
 * not in the test object: a test whose setUp() or tearDown() fails before
 * restoring them leaves them pending, and the setUp() of the next test
 * restores them (not tearDownAfterClass(): the request is gone by then, see
 * VactoryExistingSiteBase::$classModules). Otherwise the changed config
 * stayed on the site and could make the following tests fail
 * (Redmine #73031).
 */
final class ConfigChangeRecorder {

  /**
   * Values to restore: [storage key][config name][key] => value.
   *
   * The storage key is "default" for the config itself, or the langcode of a
   * language override.
   *
   * @var array
   */
  private static array $pending = [];

  /**
   * Records the value of a key before its first change.
   *
   * A second change of the same key keeps the value from before the test
   * (Redmine #72187).
   */
  public static function record(string $storage_key, string $config_name, string $key, mixed $original): void {
    if (!array_key_exists($key, self::$pending[$storage_key][$config_name] ?? [])) {
      self::$pending[$storage_key][$config_name][$key] = $original;
    }
  }

  /**
   * Whether values are waiting to be restored.
   */
  public static function hasPending(): bool {
    return self::$pending !== [];
  }

  /**
   * Restores every recorded value, then forgets them.
   *
   * Each config is forgotten before it is saved: a config that cannot be
   * saved is not retried forever by every following test.
   */
  public static function restore(ConfigFactoryInterface $config_factory, LanguageManagerInterface $language_manager): void {
    foreach (self::$pending as $storage_key => $configs) {
      foreach ($configs as $config_name => $values) {
        unset(self::$pending[$storage_key][$config_name]);
        $config = $storage_key === 'default'
          ? $config_factory->getEditable($config_name)
          : $language_manager->getLanguageConfigOverride($storage_key, $config_name);
        foreach ($values as $key => $value) {
          $config->set($key, $value);
        }
        $config->save();
      }
      unset(self::$pending[$storage_key]);
    }
  }

}
