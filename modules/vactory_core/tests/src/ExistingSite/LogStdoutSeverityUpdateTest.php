<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Update 10402 of the profile, run by drush updb: log_stdout prints all.
 *
 * A site installed with log_stdout 1.x has no severity_level; log_stdout 3
 * then only prints emergencies on stdout.
 *
 * @group vactory_core
 */
class LogStdoutSeverityUpdateTest extends VactoryExistingSiteBase {

  /**
   * Update number under test.
   */
  private const UPDATE = 10402;

  /**
   * Original severity_level, restored after the test.
   *
   * @var mixed
   */
  private $originalLevel;

  /**
   * Installed schema version of the profile before the test.
   */
  private int $originalVersion;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->originalVersion)) {
      \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_starter_kit', $this->originalVersion);
      \Drupal::configFactory()->getEditable('log_stdout.settings')->set('severity_level', $this->originalLevel)->save();
    }
    parent::tearDown();
  }

  /**
   * Without severity_level, drush updb sets it to 7 (debug).
   */
  public function testUpdateSetsSeverityLevel(): void {
    $module_path = \Drupal::service('extension.list.module')->getPath('log_stdout');
    $shipped = Yaml::decode(file_get_contents(DRUPAL_ROOT . '/' . $module_path . '/config/install/log_stdout.settings.yml'));
    $this->assertArrayHasKey('severity_level', $shipped, 'log_stdout 3 ships severity_level.');
    $definition = \Drupal::service('config.typed')->getDefinition('log_stdout.settings');
    $this->assertSame('integer', $definition['mapping']['severity_level']['type'] ?? NULL, 'Schema of log_stdout.settings.');

    $registry = \Drupal::service('update.update_hook_registry');
    $this->originalVersion = $registry->getInstalledVersion('vactory_starter_kit');
    $this->originalLevel = \Drupal::config('log_stdout.settings')->get('severity_level');

    // A site coming from log_stdout 1.x, before the update.
    \Drupal::configFactory()->getEditable('log_stdout.settings')->clear('severity_level')->save();
    $registry->setInstalledVersion('vactory_starter_kit', self::UPDATE - 1);

    $this->drush('updb -y');

    \Drupal::configFactory()->reset('log_stdout.settings');
    $this->assertSame(7, \Drupal::config('log_stdout.settings')->get('severity_level'));
    $this->assertGreaterThanOrEqual(self::UPDATE, (int) $registry->getInstalledVersion('vactory_starter_kit'));
  }

  /**
   * Runs a drush command on the site.
   */
  private function drush(string $command): void {
    $candidates = [DRUPAL_ROOT . '/vendor/bin/drush', dirname(DRUPAL_ROOT) . '/vendor/bin/drush'];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' ' . $command . ' 2>&1', $output, $code);
    $this->assertSame(0, $code, implode("\n", $output));
  }

}
