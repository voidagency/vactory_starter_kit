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

  /**
   * The fingerprints of the known salts are all listed.
   *
   * A fingerprint is never removed: a site may still use its salt.
   */
  public function testShippedFingerprintsKept(): void {
    $expected = [
      '7dd209f237abf6d8587ae090f110a17cc3682b866d99fc05cec8b54735021677',
      '3f992009889e82acb72592a13f4f5d6443593f02e2a32552a50c049980d079d1',
      '4bc3cdf8890dcd871d2b3c37fc021f6c1f5abb00ca857a56c1b435fe50313e81',
      'c6673403c84814ca22ed29343d904318374efb0c19450604e34cb822c1b166da',
      '906fa66e1dd3ed97eb7eadf8dde08ef58f6f5ec93029e30b1fefd84b590e7c0e',
    ];
    foreach ($expected as $fingerprint) {
      $this->assertContains($fingerprint, KnownHashSalts::FINGERPRINTS);
    }
  }

}
