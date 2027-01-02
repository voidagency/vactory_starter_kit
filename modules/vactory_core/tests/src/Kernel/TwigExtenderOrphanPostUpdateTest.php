<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Post update of the profile removing the orphan entry of twig_extender.
 *
 * The profile removed drupal/twig_extender from its composer in 2022 (Redmine
 * #31099) without uninstalling it: the sites that had it enabled keep an entry
 * in the system.schema key/value storage, and possibly in core.extension and
 * its configuration, for a module whose code is gone, reported at every drush
 * updb ("Module twig_extender has an entry in the system.schema key/value
 * storage, but is missing from your site", Redmine #72412). The post update
 * deletes that entry, the listing in core.extension and any configuration of
 * the module, but only when the code of the module is absent from the site.
 *
 * The state of a site is written as the module installer stored it (the
 * system.schema entry, core.extension, the configuration), then the post
 * update runs. Whether the code of the module is there depends on the project:
 * the module list service is replaced by a stub, so that both cases run the
 * same way here and on the sites, where the package is no longer installed.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class TwigExtenderOrphanPostUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The configuration of twig_extender has no schema anymore (code is gone).
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['twig_extender.settings'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 5) . '/vactory_starter_kit.post_update.php';
  }

  /**
   * Replaces the module list by a stub, with or without the code of the module.
   */
  private function stubModuleList(bool $has_code): void {
    $list = $this->createMock(ModuleExtensionList::class);
    $list->method('reset')->willReturnSelf();
    $list->method('getList')->willReturn($has_code ? ['twig_extender' => TRUE] : []);
    $this->container->set('extension.list.module', $list);
  }

  /**
   * Writes the state of a site where twig_extender was installed.
   *
   * Its system.schema entry and, optionally, its configuration and its listing
   * in core.extension are written as the module installer stored them.
   */
  private function installTwigExtender(bool $with_config = TRUE, bool $in_extension = FALSE): void {
    $this->container->get('keyvalue')->get('system.schema')->set('twig_extender', 8000);
    if ($in_extension) {
      $extension = $this->config('core.extension');
      $modules = $extension->get('module');
      $modules['twig_extender'] = 0;
      $extension->set('module', $modules)->save();
    }
    if ($with_config) {
      $this->container->get('config.storage')->write('twig_extender.settings', ['cache_ttl' => 3600]);
    }
  }

  /**
   * Runs the post update of the profile.
   */
  private function postUpdate(): string {
    return (string) vactory_starter_kit_post_update_remove_twig_extender_orphan();
  }

  /**
   * Code absent, entry present: the entry is deleted.
   */
  public function testRemovesEntryWhenCodeAbsent(): void {
    $this->stubModuleList(FALSE);
    $this->installTwigExtender(FALSE);

    $message = $this->postUpdate();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertStringContainsString('system.schema entry is deleted', $message);
  }

  /**
   * Code absent, entry and configuration present: both are deleted.
   */
  public function testRemovesEntryAndConfigWhenCodeAbsent(): void {
    $this->stubModuleList(FALSE);
    $this->installTwigExtender(TRUE);

    $message = $this->postUpdate();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertTrue($this->config('twig_extender.settings')->isNew());
    $this->assertStringContainsString('twig_extender.settings', $message);
  }

  /**
   * Code present (enabled or disabled): the entry and the config are kept.
   */
  public function testKeepsEntryAndConfigWhenCodePresent(): void {
    $this->stubModuleList(TRUE);
    $this->installTwigExtender(TRUE);

    $message = $this->postUpdate();

    $this->assertTrue($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertFalse($this->config('twig_extender.settings')->isNew());
    $this->assertStringContainsString('kept', $message);
  }

  /**
   * Code absent, no configuration: the entry is deleted without error.
   */
  public function testRemovesEntryWithoutConfig(): void {
    $this->stubModuleList(FALSE);
    $this->installTwigExtender(FALSE);

    $message = $this->postUpdate();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertStringContainsString('system.schema entry is deleted', $message);
    $this->assertStringNotContainsString('configuration deleted', $message);
  }

  /**
   * Code absent, listed in core.extension: the listing is removed too.
   */
  public function testRemovesListingFromCoreExtension(): void {
    $this->stubModuleList(FALSE);
    $this->installTwigExtender(TRUE, TRUE);
    $this->assertArrayHasKey('twig_extender', $this->config('core.extension')->get('module'));

    $message = $this->postUpdate();

    $this->assertArrayNotHasKey('twig_extender', $this->config('core.extension')->get('module'));
    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertTrue($this->config('twig_extender.settings')->isNew());
    $this->assertStringContainsString('removed from core.extension', $message);
  }

  /**
   * Code present, listed in core.extension: the listing is kept.
   */
  public function testKeepsListingWhenCodePresent(): void {
    $this->stubModuleList(TRUE);
    $this->installTwigExtender(TRUE, TRUE);

    $this->postUpdate();

    $this->assertArrayHasKey('twig_extender', $this->config('core.extension')->get('module'));
    $this->assertTrue($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertFalse($this->config('twig_extender.settings')->isNew());
  }

  /**
   * Code absent, stale module list cache: the entry is deleted.
   *
   * The module list cache may still list twig_extender after composer install
   * removed the package, when drush cr was not run before drush updb: the post
   * update scans the code on disk instead of the cached list.
   */
  public function testRemovesEntryWhenModuleListCacheIsStale(): void {
    $list = $this->container->get('extension.list.module');
    $extensions = $list->getList();
    $extensions['twig_extender'] = $extensions['system'];
    $list->reset();
    $this->container->get('cache.default')->set('core.extension.list.module', $extensions);
    $this->container->get('keyvalue')->get('system.schema')->set('twig_extender', 8000);

    $message = $this->postUpdate();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertStringContainsString('system.schema entry is deleted', $message);
  }

  /**
   * Entry already deleted by hand: no error, and it is not recreated.
   */
  public function testNoErrorWhenEntryAlreadyDeleted(): void {
    $this->stubModuleList(FALSE);

    $message = $this->postUpdate();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('twig_extender'));
    $this->assertSame('Nothing to do.', $message);
  }

}
