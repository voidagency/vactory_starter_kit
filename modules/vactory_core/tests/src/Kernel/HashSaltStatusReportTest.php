<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\KnownHashSalts;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Status report: hash salt of the site known outside it (Redmine #73457).
 *
 * Read as /admin/reports/status and drush rq read it: through the
 * requirements of the system manager, whichever hook reports the line
 * (hook_requirements() before Drupal 11.3, hook_runtime_requirements() from
 * 11.3). No salt is written here: the test salt is random, and listed by its
 * fingerprint through the setting a site uses to add its own.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class HashSaltStatusReportTest extends KernelTestBase {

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
  protected const KEY = 'vactory_core_hash_salt';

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
   * The status report, as /admin/reports/status and drush rq read it.
   */
  protected function statusReport(): array {
    return $this->container->get('system.manager')->listRequirements();
  }

  /**
   * A salt whose fingerprint is listed is an error; another one is not.
   */
  public function testKnownSaltIsReported(): void {
    // The salt of the test site is random: no line.
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());

    $salt = $this->randomMachineName(64);
    $this->setSetting('hash_salt', $salt);
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());

    // Listed, in upper case as well.
    $this->setSetting(KnownHashSalts::SETTING, [strtoupper(hash('sha256', $salt))]);
    $line = $this->statusReport()[static::KEY];
    $severity = $line['severity'];
    // An enum from Drupal 11.2 (hook_runtime_requirements()), the integer
    // before.
    $this->assertSame(REQUIREMENT_ERROR, $severity instanceof \BackedEnum ? $severity->value : $severity);
    $this->assertSame('Hash salt', (string) $line['title']);
    $this->assertSame('Known value, shared with other sites', (string) $line['value']);
    $this->assertStringContainsString("\$settings['hash_salt']", (string) $line['description']);
    // Neither the salt nor a fingerprint is printed.
    $printed = $line['title'] . $line['value'] . $line['description'];
    $this->assertStringNotContainsString($salt, $printed);
    $this->assertStringNotContainsStringIgnoringCase(hash('sha256', $salt), $printed);

    // Another salt, or a setting that is not a list of strings: no line.
    $this->setSetting('hash_salt', $salt . 'x');
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
    $this->setSetting(KnownHashSalts::SETTING, [NULL, 12, ['x']]);
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
    $this->setSetting(KnownHashSalts::SETTING, 'not-a-list');
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
  }

  /**
   * The profile lists SHA-256 fingerprints, never a salt.
   */
  public function testShippedListHoldsFingerprints(): void {
    $this->assertNotEmpty(KnownHashSalts::FINGERPRINTS);
    foreach (KnownHashSalts::FINGERPRINTS as $fingerprint) {
      $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fingerprint);
      // A fingerprint is not itself a known salt.
      $this->assertFalse(KnownHashSalts::isKnown($fingerprint));
    }
    $this->assertSame(KnownHashSalts::FINGERPRINTS, array_unique(KnownHashSalts::FINGERPRINTS));
    $this->assertFalse(KnownHashSalts::isKnown(''));
  }

}
