<?php

namespace Drupal\Tests\vactory_private_files_decoupled\ExistingSite;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * The private files endpoints, over HTTP, as the Next front calls them.
 *
 * The webform preview of the front (form-multi-steps/Preview.js) calls
 * GET /api/webform/private-files?files=<fid,fid> with the visitor's Bearer
 * token, or without token for an anonymous visitor, then links each
 * file's "_default" URL, or shows its name. Redmine #72249, #71162.
 *
 * @group vactory_private_files_decoupled
 */
class PrivateFilesEndpointTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_private_files_decoupled',
    'simple_oauth',
    'consumers',
  ];

  /**
   * Content of the test files.
   */
  private const CONTENT = 'private endpoint content';

  /**
   * Password of the test accounts.
   */
  private const PASSWORD = 'Test-Pass-72249!';

  /**
   * Owner of the first file.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $owner;

  /**
   * Owner of the second file.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $other;

  /**
   * Private file of the owner.
   *
   * @var \Drupal\file\FileInterface
   */
  private FileInterface $ownFile;

  /**
   * Private file of the other account.
   *
   * @var \Drupal\file\FileInterface
   */
  private FileInterface $otherFile;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpOauth();
    $this->owner = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $this->other = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $directory = 'private://vactory-private-endpoint-test';
    $this->assertTrue(
      \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY),
      'The private file system is configured.'
    );
    $this->ownFile = $this->createPrivateFile($directory, $this->owner);
    $this->otherFile = $this->createPrivateFile($directory, $this->other);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
    \Drupal::service('file_system')->deleteRecursive('private://vactory-private-endpoint-test');
  }

  /**
   * Creates a private file owned by the account.
   */
  private function createPrivateFile(string $directory, UserInterface $account): FileInterface {
    $uri = $directory . '/' . strtolower($this->randomMachineName(8)) . '.txt';
    file_put_contents($uri, self::CONTENT);
    $file = File::create([
      'uri' => $uri,
      'filename' => basename($uri),
      'uid' => $account->id(),
      'status' => 1,
    ]);
    $file->save();
    $this->markEntityForCleanup($file);
    return $file;
  }

  /**
   * Access token of the owner.
   */
  private function ownerToken(): string {
    $token = $this->passwordToken($this->owner->getAccountName(), self::PASSWORD);
    $this->assertSame(200, $token['status'], $token['raw']);
    return $token['body']['access_token'];
  }

  /**
   * The owner gets a signed URL for its own file only, and it downloads.
   */
  public function testOwnerGetsSignedUrlOfOwnFiles(): void {
    $fids = $this->ownFile->id() . ',' . $this->otherFile->id();
    $response = $this->bearerGet('/api/webform/private-files?files=' . $fids, $this->ownerToken());
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertCount(1, $response['body']['files'], $response['raw']);
    $file = $response['body']['files'][0];
    $this->assertSame((string) $this->ownFile->id(), (string) $file['fid']);
    $this->assertSame($this->ownFile->getFilename(), $file['file_name']);
    $this->assertStringContainsString('sessionId=', $file['_default']);

    // The front links "_default": it downloads the file without session.
    $download = $this->request('GET', $file['_default'], ['allow_redirects' => FALSE]);
    $this->assertSame(200, $download['status']);
    $this->assertSame(self::CONTENT, $download['raw']);
  }

  /**
   * An anonymous visitor gets no signed URL, for any file.
   */
  public function testAnonymousGetsNoSignedUrl(): void {
    $fids = $this->ownFile->id() . ',' . $this->otherFile->id();
    $response = $this->bearerGet('/api/webform/private-files?files=' . $fids, NULL);
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertSame(['files' => []], $response['body']);
  }

  /**
   * No file asked, or none of the visitor's: an empty list, not an error.
   */
  public function testEmptyLists(): void {
    $token = $this->ownerToken();
    $none = $this->bearerGet('/api/webform/private-files', $token);
    $this->assertSame(200, $none['status'], $none['raw']);
    $this->assertSame(['files' => []], $none['body']);

    $foreign = $this->bearerGet('/api/webform/private-files?files=' . $this->otherFile->id(), $token);
    $this->assertSame(200, $foreign['status'], $foreign['raw']);
    $this->assertSame(['files' => []], $foreign['body']);

    $empty = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $empty_token = $this->passwordToken($empty->getAccountName(), self::PASSWORD);
    $this->assertSame(200, $empty_token['status'], $empty_token['raw']);
    $mine = $this->bearerGet('/api/user/private-files', $empty_token['body']['access_token']);
    $this->assertSame(200, $mine['status'], $mine['raw']);
    $this->assertSame(['files' => [], 'count' => 0], $mine['body']);
  }

  /**
   * The account's own files, on /api/user/private-files.
   */
  public function testUserPrivateFiles(): void {
    $response = $this->bearerGet('/api/user/private-files', $this->ownerToken());
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertSame(1, $response['body']['count'], $response['raw']);
    $this->assertSame((string) $this->ownFile->id(), (string) $response['body']['files'][0]['fid']);
    $this->assertStringContainsString('sessionId=', $response['body']['files'][0]['_default']);
  }

}
