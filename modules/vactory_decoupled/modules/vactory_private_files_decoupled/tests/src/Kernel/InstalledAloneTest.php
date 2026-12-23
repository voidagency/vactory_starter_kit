<?php

namespace Drupal\Tests\vactory_private_files_decoupled\Kernel;

use Drupal\file\Entity\File;
use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use Drupal\user\Entity\User;
use Drupal\vactory_private_files_decoupled\Controller\PrivateFilesController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The module works on a site with only the modules it declares.
 *
 * The URLs of the files, given to the front and checked at the download, come
 * from downloadUrl() of drupal/file_entity, which the module did not declare:
 * on a site without file_entity, both failed with a fatal error
 * (Redmine #73177).
 *
 * @group vactory_private_files_decoupled
 */
#[RunTestsInSeparateProcesses]
class InstalledAloneTest extends ModuleInstallTestBase {

  /**
   * The file of the first account.
   */
  protected File $file;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // As "drush en" does: the module and the modules it declares.
    $this->container->get('module_installer')->install(['vactory_private_files_decoupled']);
    $this->container->get('current_user')->setAccount(User::load(1));
    file_put_contents('public://document.txt', 'Document');
    $this->file = File::create(['uri' => 'public://document.txt', 'uid' => 1]);
    $this->file->save();
  }

  /**
   * The endpoint of the files of the account gives their URLs.
   */
  public function testFilesOfAccount(): void {
    $controller = $this->container->get('class_resolver')->getInstanceFromDefinition(PrivateFilesController::class);
    $response = $controller->getUserPrivateFiles(Request::create('/api/user/private-files'));
    $files = json_decode($response->getContent(), TRUE)['files'];
    $this->assertCount(1, $files);
    $this->assertSame($this->file->id(), $files[0]['fid']);
    $this->assertSame($this->file->downloadUrl()->toString(), $files[0]['_default']);
  }

  /**
   * The download access checks the token against the URL of the file.
   */
  public function testDownloadAccess(): void {
    $request = Request::create('/system/files/document.txt', 'GET', ['sessionId' => 'wrong', 'timestamp' => time()]);
    $request->attributes->set('_route', 'system.files');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $access = vactory_private_files_decoupled_file_access($this->file, 'download', User::load(1));
    $this->assertFalse($access->isAllowed());
  }

}
