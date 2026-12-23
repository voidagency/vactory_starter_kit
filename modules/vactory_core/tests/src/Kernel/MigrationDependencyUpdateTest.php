<?php

namespace Drupal\Tests\vactory_core\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10005 of vactory_core: migrations removed with their module.
 *
 * Sites installed before Redmine #72858 have the default migration of
 * vactory_blog without a dependency on the module: uninstalling the module
 * left it, and enabling the module again failed.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class MigrationDependencyUpdateTest extends ModuleInstallTestBase {

  /**
   * The migration of an existing site is removed with its module.
   */
  public function testUpdatedMigrationIsRemovedWithItsModule(): void {
    $installer = $this->container->get('module_installer');
    $installer->install(['vactory_core', 'vactory_blog']);
    $name = 'migrate_plus.migration.node_vactory_blog_migration_default';
    // As on a site installed with the former config.
    $this->config($name)->clear('dependencies')->save();

    \Drupal::moduleHandler()->loadInclude('vactory_core', 'install');
    $message = (string) vactory_core_update_10005();
    $this->assertStringContainsString('node_vactory_blog_migration_default', $message);
    $this->assertSame(['vactory_blog'], $this->config($name)->get('dependencies.enforced.module'));
    // A second run changes nothing.
    $this->assertSame('No config of the content modules to update.', (string) vactory_core_update_10005());

    $installer->uninstall(['vactory_blog']);
    $this->assertTrue($this->config($name)->isNew(), 'The migration is removed with vactory_blog.');
    $installer->install(['vactory_blog']);
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('vactory_blog'));
  }

}
