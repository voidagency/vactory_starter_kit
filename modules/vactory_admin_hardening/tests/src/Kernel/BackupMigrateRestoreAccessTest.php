<?php

namespace Drupal\Tests\vactory_admin_hardening\Kernel;

use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Restore, download, manual backup and source/destination edits are closed.
 *
 * Redmine #73308: requests to the real routes of backup_migrate, by an
 * administrator who has every permission. Skipped where backup_migrate is not
 * in the codebase (the CI of the profile): the profile no longer requires it.
 *
 * @group vactory_admin_hardening
 */
#[RunTestsInSeparateProcesses]
class BackupMigrateRestoreAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'vactory_admin_hardening',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!$this->container->get('extension.list.module')->exists('backup_migrate')) {
      // The profile no longer requires backup_migrate: the relay only acts on
      // a project that requires it itself. The Unit test of the route
      // subscriber covers the denied routes without the module.
      $this->markTestSkipped('backup_migrate is not in the codebase: the profile no longer requires it.');
    }
    // vactory_admin_hardening is found in the profile, as on a site, when the
    // container is rebuilt.
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['backup_migrate']);
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user', 'backup_migrate']);
    // Anonymous, then uid 1, then the administrator of the test.
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    $this->setCurrentUser($this->createUser([], NULL, TRUE));
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Restore, download and manual backup answer 403, the other pages 200.
   */
  public function testRestoreDeniedBackupAllowed(): void {
    $base = '/admin/config/development/backup_migrate';
    $this->assertSame(403, $this->statusOf("$base/restore"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/backups/private_files/restore/backup.mysql.gz"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/backups/private_files/download/backup.mysql.gz"));
    $this->assertSame(403, $this->statusOf($base));
    $this->assertSame(403, $this->statusOf("$base/advanced"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/add"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/edit/private_files"));
    $this->assertSame(403, $this->statusOf("$base/settings/source/add"));
    $this->assertSame(403, $this->statusOf("$base/settings/source/edit/default_db"));
    $this->assertSame(200, $this->statusOf("$base/backups"));
    $this->assertSame(200, $this->statusOf("$base/schedule"));
    $this->assertSame(200, $this->statusOf("$base/settings"));
    $this->assertSame(200, $this->statusOf("$base/settings/destination"));
    $this->assertSame(200, $this->statusOf("$base/settings/source"));
    $this->assertSame(200, $this->statusOf("$base/settings/destination/delete/private_files"));
    $this->assertSame(200, $this->statusOf("$base/settings/source/delete/default_db"));
    $this->assertSame(200, $this->statusOf("$base/schedule/add"));
    $this->assertSame(200, $this->statusOf("$base/schedule/edit/daily_schedule"));
  }

  /**
   * The super user is denied the closed routes too.
   */
  public function testSuperUserDenied(): void {
    $access = $this->container->get('access_manager');
    $super_user = User::load(1);
    $backup = [
      'backup_migrate_destination' => 'private_files',
      'backup_id' => 'backup.mysql.gz',
    ];
    $this->assertFalse($access->checkNamedRoute('backup_migrate.restore', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.backup_restore', $backup, $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.backup_download', $backup, $super_user));
    $this->assertFalse($access->checkNamedRoute('backup_migrate.quick_backup', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('backup_migrate.advanced_backup', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.add_form', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.edit_form', ['backup_migrate_destination' => 'private_files'], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_source.add_form', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_source.edit_form', ['backup_migrate_source' => 'default_db'], $super_user));
    $this->assertTrue($access->checkNamedRoute('backup_migrate.backups', [], $super_user));
    $this->assertTrue($access->checkNamedRoute('entity.backup_migrate_destination.collection', [], $super_user));
    $this->assertTrue($access->checkNamedRoute('entity.backup_migrate_source.collection', [], $super_user));
    $this->assertTrue($access->checkNamedRoute('entity.backup_migrate_schedule.collection', [], $super_user));
  }

  /**
   * The "Backup and Migrate" entry leaves the administration menu.
   *
   * Its parent link points to the manual backup form, so its children (saved
   * backups, schedule, settings) go with it; their pages stay reachable.
   */
  public function testAdminMenuEntryHidden(): void {
    $this->container->get('plugin.manager.menu.link')->rebuild();
    $tree = $this->container->get('menu.link_tree');
    $parameters = (new MenuTreeParameters())->setRoot('system.admin_config_development')->excludeRoot();
    $manipulators = [
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
    ];
    $tree_items = $tree->transform($tree->load('admin', $parameters), $manipulators);
    $visible = array_keys(array_filter($tree_items, fn ($item) => $item->access->isAllowed()));
    $this->assertContains('system.performance_settings', $visible);
    $this->assertNotContains('backup_migrate.quick_backup', $visible);
  }

  /**
   * Sends a GET request and returns the status code.
   */
  private function statusOf(string $path): int {
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

}
