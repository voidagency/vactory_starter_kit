<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Status report: Shield enabled without credentials (Redmine #73149).
 *
 * Read as /admin/reports/status and drush rq read it: through the
 * requirements of the system manager, whichever hook reports the line
 * (hook_requirements() before Drupal 11.3, hook_runtime_requirements() from
 * 11.3).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ShieldCredentialsStatusReportTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads the
   * status report, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * Key of the line in the status report.
   */
  protected const KEY = 'vactory_core_shield_credentials';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies(['vactory_core']);
    // The install profile is an installed module on a site: the requirements
    // of system read it.
    $this->enableModules(['vactory_starter_kit']);
  }

  /**
   * Sets the Shield settings.
   */
  protected function setShield(bool $enabled, string $user, string $pass): void {
    $this->config('shield.settings')
      ->set('shield_enable', $enabled)
      ->set('credential_provider', 'shield')
      ->set('credentials.shield.user', $user)
      ->set('credentials.shield.pass', $pass)
      ->save();
  }

  /**
   * The status report, as /admin/reports/status and drush rq read it.
   */
  protected function statusReport(): array {
    return $this->container->get('system.manager')->listRequirements();
  }

  /**
   * Shield enabled with an empty user or password: an error.
   */
  public function testEmptyCredentialsAreReported(): void {
    // Without the Shield module: no line.
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());

    $this->enableModules(['shield']);
    $this->setShield(TRUE, '', ' ');
    $line = $this->statusReport()[static::KEY];
    $severity = $line['severity'];
    // An enum from Drupal 11.2 (hook_runtime_requirements()), the integer
    // before.
    $this->assertSame(REQUIREMENT_ERROR, $severity instanceof \BackedEnum ? $severity->value : $severity);
    $this->assertSame('Shield credentials', (string) $line['title']);
    $this->assertSame('Empty user or password', (string) $line['value']);
    $this->assertSame('Shield is enabled without Basic Auth credentials: anyone can log in with an empty user and password. Set them in the Shield settings.', (string) $line['description']);

    // Credentials set, or Shield off: no line.
    $this->setShield(TRUE, 'admin', 's3cret');
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
    $this->setShield(FALSE, '', '');
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
  }

}
