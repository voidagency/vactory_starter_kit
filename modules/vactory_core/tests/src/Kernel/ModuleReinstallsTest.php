<?php

namespace Drupal\Tests\vactory_core\Kernel;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Each module of the profile uninstalls, then installs again.
 *
 * Projects uninstall a module of the profile ("drush pmu", Features) and
 * enable it again later, without a cron in between. A module that leaves its
 * config behind does not install again (PreExistingConfigException), and an
 * error during the uninstall leaves the module half removed (Redmine #72858).
 * ModuleInstallsAloneTest installs each module once; this test goes on with
 * an uninstall and a second install, as "drush pmu" then "drush en" do.
 *
 * Not every module: about 20 s a module, 70 min for the whole profile. The
 * modules of REINSTALLED: those that ship a migration or a queue, and those
 * that purge field data in their uninstall.
 *
 * @group vactory_core
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class ModuleReinstallsTest extends ModuleInstallTestBase {

  /**
   * The modules uninstalled then installed again.
   */
  const REINSTALLED = [
    // Default migrations (migrate_plus) and entity queues.
    'vactory_academy',
    'vactory_blog',
    'vactory_event',
    'vactory_faq',
    'vactory_glossary',
    'vactory_job_ads',
    'vactory_locator',
    'vactory_mediatheque',
    'vactory_news',
    'vactory_news_migrate',
    'vactory_publication',
    // Field data purged in hook_uninstall() (Redmine #72284, #72291).
    'vactory_content_package',
    'vactory_revisions',
    'vactory_taxonomy_results',
    'vactory_views_pretty_path',
    // Votes (votingapi).
    'vactory_rate',
    // Block created by hook_install(), kept by the uninstall (Redmine #72865).
    'vactory_header',
  ];

  /**
   * The module uninstalls without leaving its config, then installs again.
   */
  #[DataProvider('reinstalledModules')]
  public function testReinstalls(string $module, string $info_file): void {
    $installer = $this->container->get('module_installer');
    $installer->install([$module]);
    $installer->uninstall([$module]);

    $this->assertFalse(\Drupal::moduleHandler()->moduleExists($module));
    $left = array_filter(
      self::installConfigNames(dirname($info_file)),
      fn(string $name) => !\Drupal::config($name)->isNew(),
    );
    $this->assertSame([], array_values($left), 'The config of ' . $module . ' is removed by its uninstall.');

    $installer->install([$module]);
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists($module));
  }

  /**
   * The entity queues of vactory_tender leave with the module.
   *
   * Vactory_tender itself does not install again: its content type and its
   * webform have no dependency on it and stay (Redmine #72858). Only its
   * queues are checked here.
   */
  public function testTenderQueuesLeaveWithTheModule(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['vactory_tender']);
    $installer->uninstall(['vactory_tender']);
    foreach (['tender_three_columns', 'tender_two_columns'] as $queue) {
      $this->assertTrue(\Drupal::config('entityqueue.entity_queue.' . $queue)->isNew(), $queue . ' is removed with vactory_tender.');
    }
  }

  /**
   * The default header of vactory_header is kept, not created twice.
   *
   * Its block depends on its block content, not on the module: both stay
   * after the uninstall. The second install keeps them, with the settings
   * a site may have changed (Redmine #72865).
   */
  public function testHeaderBlockKeptOnReinstall(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['vactory_header']);
    $installer->uninstall(['vactory_header']);
    $installer->install(['vactory_header']);

    $this->assertNotNull(\Drupal::entityTypeManager()->getStorage('block')->load('vactory_decoupled_default_header'));
    $headers = \Drupal::entityTypeManager()->getStorage('block_content')->loadByProperties(['info' => 'Default header']);
    $this->assertCount(1, $headers, 'One default header block content.');
  }

  /**
   * The modules of REINSTALLED.
   *
   * @return array<string, string[]>
   *   Module name and path of its .info.yml, keyed by module name.
   */
  public static function reinstalledModules(): array {
    return array_intersect_key(static::modules(), array_flip(self::REINSTALLED));
  }

  /**
   * Modules uninstalled together, next to modules that stay installed.
   *
   * @return array<string, string[][]>
   *   The modules uninstalled in one call, as "drush pmu a b" does, and the
   *   modules that stay installed, keyed by a label.
   */
  public static function moduleGroups(): array {
    return [
      'publication and smart search in one call' => [['vactory_publication', 'vactory_smart_search'], []],
      // Votingapi deletes the votes of every deleted content entity, the
      // entity subqueues of the modules too (string IDs, refused by MySQL).
      'blog next to votingapi' => [['vactory_blog'], ['vactory_rate']],
    ];
  }

  /**
   * Modules uninstalled in one call uninstall, then install again.
   *
   * @param string[] $modules
   *   The modules uninstalled and installed again.
   * @param string[] $kept
   *   The modules installed first, that stay installed.
   */
  #[DataProvider('moduleGroups')]
  public function testGroupReinstalls(array $modules, array $kept): void {
    $installer = $this->container->get('module_installer');
    if ($kept) {
      $installer->install($kept);
    }
    $installer->install($modules);
    $installer->uninstall($modules);
    foreach ($modules as $module) {
      $this->assertFalse(\Drupal::moduleHandler()->moduleExists($module));
    }
    $installer->install($modules);
    foreach (array_merge($kept, $modules) as $module) {
      $this->assertTrue(\Drupal::moduleHandler()->moduleExists($module));
    }
  }

  /**
   * The names of the config a module installs from config/install.
   *
   * @param string $path
   *   The folder of the module.
   *
   * @return string[]
   *   Config names.
   */
  protected static function installConfigNames(string $path): array {
    $names = [];
    foreach (glob($path . '/config/install/*.yml') ?: [] as $file) {
      $names[] = basename($file, '.yml');
    }
    return $names;
  }

}
