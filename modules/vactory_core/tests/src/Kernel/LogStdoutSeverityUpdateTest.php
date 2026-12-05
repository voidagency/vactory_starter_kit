<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * Update 10402 of the profile: log_stdout 3 keeps printing every level.
 *
 * @group vactory_core
 */
class LogStdoutSeverityUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'log_stdout'];

  /**
   * {@inheritdoc}
   *
   * Log_stdout 3.0.0 declares its schema under syslog.settings.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * A site coming from log_stdout 1.x (no severity_level) gets 7.
   */
  public function testSeverityLevelSetWhenAbsent(): void {
    $this->installConfig(['log_stdout']);
    $config = $this->config('log_stdout.settings');
    $shipped = $config->get('severity_level');
    if ($shipped === NULL) {
      $this->markTestSkipped('log_stdout 1.x: no severity_level.');
    }
    require_once dirname(__DIR__, 5) . '/vactory_starter_kit.install';

    // Shipped value kept.
    vactory_starter_kit_update_10402();
    $this->assertSame($shipped, $this->config('log_stdout.settings')->get('severity_level'));

    // Key absent (site installed with log_stdout 1.x): debug.
    $config->clear('severity_level')->save();
    vactory_starter_kit_update_10402();
    $this->assertSame(7, $this->config('log_stdout.settings')->get('severity_level'));
  }

}
