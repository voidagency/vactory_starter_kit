<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\Core\Serialization\Yaml;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Checks the config shipped by the profile against its schema.
 *
 * Every file of config/install and config/optional, in the profile and in
 * its enabled modules, is checked against the schema of the site. A value
 * of the wrong type (an integer for a boolean, for example) fails the test.
 * A key without schema, or a file whose config name has no schema at all,
 * fails only if it is not listed in the baseline file
 * tests/fixtures/shipped-config-missing-schema.txt. A line of the baseline
 * whose file was checked and whose key now has a schema fails too: the line
 * must be removed, so that the key is checked again.
 *
 * The schema definitions are read again from the code of the enabled modules
 * before the check (Redmine #72409): a schema cache built before a module
 * shipped its schema would otherwise hide the values of the wrong type.
 *
 * @group vactory_core
 */
class ShippedConfigSchemaTest extends ExistingSiteBase {

  use SchemaCheckTrait;

  /**
   * Shipped config has no value of the wrong type, and no new missing schema.
   */
  public function testShippedConfigMatchesSchema(): void {
    $typed_config = \Drupal::service('config.typed');
    $typed_config->clearCachedDefinitions();
    $root = \Drupal::service('extension.list.profile')->getPath('vactory_starter_kit');

    $baseline = $this->baseline();
    $checked = 0;
    $type_errors = [];
    $missing = [];
    $checked_files = [];
    foreach ($this->shippedConfigFiles($root) as $relative => $file) {
      $checked_files[$relative] = TRUE;
      $name = basename($file, '.yml');
      if (!$typed_config->hasConfigSchema($name)) {
        // A file without any schema is a missing schema for every key.
        $missing[] = "$relative | (no schema)";
        continue;
      }
      $checked++;
      $data = Yaml::decode(file_get_contents($file));
      $result = $this->checkConfigSchema($typed_config, $name, $data);
      foreach (is_array($result) ? $result : [] as $key => $error) {
        if ($error === 'missing schema') {
          $missing[] = "$relative | $key";
        }
        else {
          $type_errors[] = "$relative | $key | $error";
        }
      }
    }

    $new_missing = array_values(array_filter($missing, fn ($line) => !isset($baseline[$line])));
    $stale = array_values(array_filter(
      array_keys(array_diff_key($baseline, array_flip($missing))),
      fn ($line) => isset($checked_files[strstr($line, ' | ', TRUE)]),
    ));

    $this->assertGreaterThan(0, $checked, 'No shipped config was checked.');
    $this->assertSame([], $type_errors, 'Shipped config values must match the type of their schema.');
    $this->assertSame([], $new_missing, 'Shipped config keys without schema must be fixed, or listed in tests/fixtures/shipped-config-missing-schema.txt with a ticket.');
    $this->assertSame([], $stale, 'These keys now have a schema: remove them from tests/fixtures/shipped-config-missing-schema.txt.');
  }

  /**
   * Returns the shipped config files, keyed by path relative to the profile.
   *
   * @param string $root
   *   The path of the profile.
   *
   * @return string[]
   *   The files of config/install and config/optional of the profile and of
   *   its enabled modules.
   */
  private function shippedConfigFiles(string $root): array {
    $dirs = [$root];
    foreach (\Drupal::moduleHandler()->getModuleList() as $module) {
      if (str_starts_with($module->getPath(), $root . '/')) {
        $dirs[] = $module->getPath();
      }
    }
    $files = [];
    foreach ($dirs as $dir) {
      foreach (['install', 'optional'] as $sub) {
        foreach (glob("$dir/config/$sub/*.yml") ?: [] as $file) {
          $files[substr($file, strlen($root) + 1)] = $file;
        }
      }
    }
    return $files;
  }

  /**
   * Returns the known keys without schema, keyed by "file | key".
   */
  private function baseline(): array {
    $file = dirname(__DIR__, 2) . '/fixtures/shipped-config-missing-schema.txt';
    $lines = array_filter(array_map('trim', file($file)), fn ($line) => $line !== '' && !str_starts_with($line, '#'));
    return array_fill_keys($lines, TRUE);
  }

}
