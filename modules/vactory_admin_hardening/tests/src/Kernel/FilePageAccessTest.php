<?php

namespace Drupal\Tests\vactory_admin_hardening\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Site\Settings;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The page of a file (File Entity) over HTTP.
 *
 * @group vactory_admin_hardening
 */
#[RunTestsInSeparateProcesses]
class FilePageAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'file_entity',
    'filter',
    'image',
    'path_alias',
    'text',
    'token',
    'views',
  ];

  /**
   * A public file.
   *
   * @var \Drupal\file\FileInterface
   */
  protected FileInterface $file;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'file_entity']);
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    // Both roles may see the files, as on a site.
    foreach ([RoleInterface::ANONYMOUS_ID, RoleInterface::AUTHENTICATED_ID] as $role) {
      Role::load($role)->grantPermission('access content')->grantPermission('view files')->save();
    }
    file_put_contents('public://brochure.txt', 'Brochure');
    $this->file = File::create([
      'uri' => 'public://brochure.txt',
      'filename' => 'brochure.txt',
      'type' => 'document',
      'uid' => 1,
    ]);
    $this->file->setPermanent();
    $this->file->save();
    PathAlias::create(['path' => '/file/' . $this->file->id(), 'alias' => '/our-brochure'])->save();
  }

  /**
   * Without the module, everyone opens the page of a file.
   */
  public function testWithoutModule(): void {
    $this->assertSame(200, $this->get('/file/' . $this->file->id(), new AnonymousUserSession()));
    $this->assertSame(200, $this->get('/our-brochure', new AnonymousUserSession()));
  }

  /**
   * With it, the page is refused to a visitor and to a simple account.
   */
  public function testRefused(): void {
    $member = $this->createUser();
    $this->enableModules(['vactory_admin_hardening']);
    foreach (['/file/' . $this->file->id(), '/our-brochure'] as $path) {
      $this->assertSame(403, $this->get($path, new AnonymousUserSession()), "Visitor on $path");
      $this->assertSame(403, $this->get($path, $member), "Account without the permission on $path");
    }
  }

  /**
   * An editor still opens it, and an unknown file is still not found.
   */
  public function testEditor(): void {
    $editor = $this->createUser(['access administration pages']);
    $this->enableModules(['vactory_admin_hardening']);
    $this->assertSame(200, $this->get('/file/' . $this->file->id(), $editor));
    $this->assertSame(404, $this->get('/file/999999', $editor));
  }

  /**
   * The permission does not replace the access to the file.
   */
  public function testFileAccessStillChecked(): void {
    Role::load(RoleInterface::AUTHENTICATED_ID)->revokePermission('view files')->save();
    $editor = $this->createUser(['access administration pages']);
    $this->enableModules(['vactory_admin_hardening']);
    $this->assertSame(403, $this->get('/file/' . $this->file->id(), $editor));
  }

  /**
   * The download route of File Entity does not change.
   */
  public function testDownloadUnchanged(): void {
    $routes = $this->container->get('router.route_provider');
    $this->container->get('router.builder')->rebuild();
    $before = $routes->getRouteByName('file_entity.file_download')->getRequirements();
    $this->enableModules(['vactory_admin_hardening']);
    $this->container->get('router.builder')->rebuild();
    $after = $this->container->get('router.route_provider')->getRouteByName('file_entity.file_download')->getRequirements();
    $this->assertSame($before, $after);
  }

  /**
   * Values of the setting, and what a visitor gets.
   */
  public static function settingProvider(): array {
    return [
      'TRUE' => [TRUE, 200],
      'FALSE' => [FALSE, 403],
      'text' => ['1', 403],
      'number' => [1, 403],
    ];
  }

  /**
   * Only TRUE in settings.php gives the pages back to everyone.
   *
   * @dataProvider settingProvider
   */
  #[DataProvider('settingProvider')]
  public function testSetting(mixed $value, int $expected): void {
    new Settings(['vactory_admin_hardening_public_file_pages' => $value] + Settings::getAll());
    $this->enableModules(['vactory_admin_hardening']);
    $this->assertSame($expected, $this->get('/file/' . $this->file->id(), new AnonymousUserSession()));
  }

  /**
   * Requests an address as an account and returns the status.
   */
  private function get(string $path, AccountInterface $account): int {
    $this->container->get('router.builder')->rebuild();
    $this->container->get('current_user')->setAccount($account);
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

}
