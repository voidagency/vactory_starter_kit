<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Runs the profile updates 10001 and 10002 on a site in their prior state.
 *
 * The updates are found and run by the update system of core, as
 * "drush updb" does (update_get_update_list(), update_do_one()).
 *
 * Redmine #71707.
 *
 * @group vactory_core
 */
class ProfileStatusReportUpdateTest extends ExistingSiteBase {

  /**
   * Module uninstalled by vactory_starter_kit_update_10001().
   */
  const FILTER_MODULE = 'admin_toolbar_links_access_filter';

  /**
   * Schema version of the profile before the test.
   *
   * @var int|string
   */
  protected $schemaVersion;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once DRUPAL_ROOT . '/core/includes/update.inc';
    \Drupal::moduleHandler()->loadInclude('vactory_starter_kit', 'install');
    $this->schemaVersion = \Drupal::service('update.update_hook_registry')->getInstalledVersion('vactory_starter_kit');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Leave the site as the profile installs it, whatever the test reached.
    if (\Drupal::moduleHandler()->moduleExists(self::FILTER_MODULE)) {
      \Drupal::service('module_installer')->uninstall([self::FILTER_MODULE]);
    }
    if (function_exists('_vactory_starter_kit_install_file_path_field')) {
      _vactory_starter_kit_install_file_path_field();
    }
    \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_starter_kit', $this->schemaVersion);
    parent::tearDown();
  }

  /**
   * Update 10001 uninstalls Admin Toolbar Links Access Filter.
   */
  public function testUpdateUninstallsLinksAccessFilter(): void {
    if (!\Drupal::service('extension.list.module')->exists(self::FILTER_MODULE)) {
      $this->markTestSkipped(self::FILTER_MODULE . ' is not in the codebase.');
    }
    // A site installed before the update: the profile installed the module.
    \Drupal::service('module_installer')->install([self::FILTER_MODULE]);
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists(self::FILTER_MODULE));

    $this->runProfileUpdate(10001);

    $this->assertFalse(\Drupal::moduleHandler()->moduleExists(self::FILTER_MODULE));
    $this->assertArrayNotHasKey(self::FILTER_MODULE, \Drupal::config('core.extension')->get('module'));
  }

  /**
   * Update 10002 installs the definition of the path field of files.
   */
  public function testUpdateInstallsFilePathField(): void {
    $module_handler = \Drupal::moduleHandler();
    if (!$module_handler->moduleExists('file_entity') || !$module_handler->moduleExists('pathauto')) {
      $this->markTestSkipped('file_entity and pathauto are not both enabled.');
    }
    // A site where pathauto was enabled after file_entity: the definition of
    // the field is missing, and the status report shows an error.
    $update_manager = \Drupal::entityDefinitionUpdateManager();
    $definition = $update_manager->getFieldStorageDefinition('path', 'file');
    if ($definition) {
      $update_manager->uninstallFieldStorageDefinition($definition);
    }
    $this->assertArrayHasKey('file', $update_manager->getChangeSummary());

    $this->runProfileUpdate(10002);

    $this->assertNotNull($update_manager->getFieldStorageDefinition('path', 'file'));
    $this->assertArrayNotHasKey('file', $update_manager->getChangeSummary());
  }

  /**
   * Runs one update of the profile through the update system of core.
   *
   * @param int $number
   *   The update number.
   */
  protected function runProfileUpdate(int $number): void {
    $registry = \Drupal::service('update.update_hook_registry');
    $registry->setInstalledVersion('vactory_starter_kit', $number - 1);
    $pending = update_get_update_list()['vactory_starter_kit']['pending'] ?? [];
    $this->assertArrayHasKey($number, $pending, 'Update ' . $number . ' of the profile is not pending.');

    // As the batch of drush updb: finished unless the update says otherwise.
    $context = ['sandbox' => [], 'finished' => 1];
    update_do_one('vactory_starter_kit', $number, [], $context);
    $this->assertTrue($context['results']['vactory_starter_kit'][$number]['results']['success'] ?? FALSE, 'Update ' . $number . ' failed.');
    $this->assertSame($number, (int) $registry->getInstalledVersion('vactory_starter_kit'));
  }

}
