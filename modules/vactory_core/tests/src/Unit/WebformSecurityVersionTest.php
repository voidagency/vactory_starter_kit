<?php

namespace Drupal\Tests\vactory_core\Unit;

use Composer\Semver\Semver;
use Drupal\Tests\UnitTestCase;

/**
 * The profile does not accept a Webform release with a known vulnerability.
 *
 * Fixed in 6.3.2, security advisories of 2026-12-09 (Redmine #72463).
 *
 * @group vactory_core
 */
class WebformSecurityVersionTest extends UnitTestCase {

  /**
   * First release of the 6.3 branch without the known vulnerabilities.
   */
  private const FIXED = '6.3.2';

  /**
   * The requirement of the profile excludes the vulnerable releases.
   *
   * Composer matches a release against the requirement with Semver, as here.
   *
   * @param string $version
   *   A Webform release.
   * @param bool $accepted
   *   Whether the profile may accept it.
   *
   * @dataProvider providerReleases
   */
  public function testRequirement(string $version, bool $accepted): void {
    $constraint = $this->readComposerFile('composer.json')['require']['drupal/webform'];
    $this->assertSame($accepted, Semver::satisfies($version, $constraint), sprintf('drupal/webform %s with the requirement "%s" of the profile.', $version, $constraint));
  }

  /**
   * Returns Webform releases, and whether the profile may accept them.
   *
   * @return array
   *   Release and expected answer, keyed by case.
   */
  public static function providerReleases(): array {
    return [
      '6.2.12, vulnerable' => ['6.2.12', FALSE],
      '6.3.0, vulnerable' => ['6.3.0', FALSE],
      '6.3.1, vulnerable' => ['6.3.1', FALSE],
      '6.3.2, fixed' => ['6.3.2', TRUE],
      '6.3.3, later fix' => ['6.3.3', TRUE],
    ];
  }

  /**
   * The lock of the profile has a fixed release.
   */
  public function testLockedRelease(): void {
    $lock = $this->readComposerFile('composer.lock');
    $locked = NULL;
    foreach (array_merge($lock['packages'], $lock['packages-dev'] ?? []) as $package) {
      if ($package['name'] === 'drupal/webform') {
        $locked = $package['version'];
      }
    }
    $this->assertNotNull($locked, 'drupal/webform is missing from composer.lock.');
    $this->assertTrue(version_compare($locked, self::FIXED, '>='), sprintf('drupal/webform %s in composer.lock: %s or later is required.', $locked, self::FIXED));
  }

  /**
   * Reads a composer file of the profile.
   *
   * @param string $name
   *   File name, in the root of the profile.
   *
   * @return array
   *   The decoded file.
   */
  private function readComposerFile(string $name): array {
    return json_decode(file_get_contents(dirname(__DIR__, 5) . '/' . $name), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
