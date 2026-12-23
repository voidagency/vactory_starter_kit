<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\ProfileModuleCopies;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Status report: module of the profile replaced by a copy (Redmine #71845).
 *
 * A project that keeps a copy of a module of the profile under the same
 * machine name (modules/custom/vactory_banner, …) has the copy loaded by
 * Drupal. The copy here is tests/fixtures/module_copy/modules/vactory_banner,
 * discovered as a site directory of higher precedence than the profile, as
 * modules/custom is on a site: the extension discovery reads it only when the
 * test points the "test_parent_site" setting to it.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ProfileModuleCopiesTest extends KernelTestBase {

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
  protected const KEY = 'vactory_core_profile_module_copies';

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
   * Path of the profile, relative to the Drupal root.
   */
  protected function profilePath(): string {
    return $this->container->get('extension.list.profile')->getPath('vactory_starter_kit');
  }

  /**
   * Modules of the profile loaded from the profile: no line.
   */
  public function testNoCopy(): void {
    $this->assertSame($this->profilePath() . '/modules/vactory_core', $this->container->get('extension.list.module')->getPath('vactory_core'));
    $this->assertArrayNotHasKey(static::KEY, $this->statusReport());
    // The scan of the profile is cached until the next cache rebuild.
    $cached = $this->container->get('cache.default')->get(ProfileModuleCopies::CID);
    $this->assertSame($this->profilePath() . '/modules/vactory_core', $cached->data['modules']['vactory_core'] ?? NULL);
    // Tests and fixtures are skipped, as by the extension discovery of a site.
    $this->assertSame($this->profilePath() . '/modules/vactory_banner', $cached->data['modules']['vactory_banner'] ?? NULL);
  }

  /**
   * A copy of a module of the profile is loaded: a warning lists it.
   */
  public function testCopyIsReported(): void {
    $profile = $this->profilePath();
    $copy = $profile . '/modules/vactory_core/tests/fixtures/module_copy';
    $this->setSetting('test_parent_site', $copy);
    $this->container->get('extension.list.module')->reset();
    $this->enableModules(['vactory_banner']);
    // Drupal loads the copy, not the module of the profile.
    $loaded = $this->container->get('extension.list.module')->getPath('vactory_banner');
    $this->assertSame($copy . '/modules/vactory_banner', $loaded);
    $this->assertSame($loaded, $this->container->get('module_handler')->getModule('vactory_banner')->getPath());

    $report = $this->statusReport();
    $this->assertArrayHasKey(static::KEY, $report);
    $line = $report[static::KEY];
    // An enum from Drupal 11.2 (hook_runtime_requirements()), the integer
    // before.
    $severity = $line['severity'];
    $this->assertSame(REQUIREMENT_WARNING, $severity instanceof \BackedEnum ? $severity->value : $severity);
    $this->assertSame('Profile modules replaced by a copy', (string) $line['title']);
    $this->assertSame('1 module', (string) $line['value']);
    $description = (string) $this->container->get('renderer')->renderInIsolation($line['description']);
    $this->assertStringContainsString("vactory_banner: $loaded loaded instead of $profile/modules/vactory_banner", $description);
    $this->assertStringContainsString('docs/module-copies.md', $description);
    // vactory_core itself is loaded from the profile: not listed.
    $this->assertStringNotContainsString('vactory_core:', $description);
  }

}
