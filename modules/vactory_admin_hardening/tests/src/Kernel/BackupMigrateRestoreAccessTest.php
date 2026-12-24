<?php

namespace Drupal\Tests\vactory_admin_hardening\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Restore and download of backup_migrate go through Drush only.
 *
 * Redmine #73308: requests to the real routes of backup_migrate, by an
 * administrator who has every permission.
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
    'backup_migrate',
    'vactory_admin_hardening',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
   * Restore and download answer 403, backup pages 200.
   */
  public function testRestoreDeniedBackupAllowed(): void {
    $base = '/admin/config/development/backup_migrate';
    $this->assertSame(403, $this->statusOf("$base/restore"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/backups/private_files/restore/backup.mysql.gz"));
    $this->assertSame(403, $this->statusOf("$base/settings/destination/backups/private_files/download/backup.mysql.gz"));
    $this->assertSame(200, $this->statusOf($base));
    $this->assertSame(200, $this->statusOf("$base/backups"));
    $this->assertSame(200, $this->statusOf("$base/settings"));
  }

  /**
   * The super user is denied restore and download too.
   */
  public function testSuperUserDenied(): void {
    $access = $this->container->get('access_manager');
    $super_user = User::load(1);
    $this->assertFalse($access->checkNamedRoute('backup_migrate.restore', [], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.backup_restore', [
      'backup_migrate_destination' => 'private_files',
      'backup_id' => 'backup.mysql.gz',
    ], $super_user));
    $this->assertFalse($access->checkNamedRoute('entity.backup_migrate_destination.backup_download', [
      'backup_migrate_destination' => 'private_files',
      'backup_id' => 'backup.mysql.gz',
    ], $super_user));
    $this->assertTrue($access->checkNamedRoute('backup_migrate.quick_backup', [], $super_user));
  }

  /**
   * Sends a GET request and returns the status code.
   */
  private function statusOf(string $path): int {
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

}
