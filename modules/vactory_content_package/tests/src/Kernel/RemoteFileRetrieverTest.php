<?php

namespace Drupal\Tests\vactory_content_package\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\file\FileInterface;
use Drupal\vactory_content_package\RemoteFileRetriever;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Remote file download that replaces system_retrieve_file().
 *
 * @group vactory_content_package
 * @coversDefaultClass \Drupal\vactory_content_package\RemoteFileRetriever
 */
#[RunTestsInSeparateProcesses]
class RemoteFileRetrieverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'file', 'user'];

  /**
   * Queued HTTP responses.
   *
   * @var \GuzzleHttp\Handler\MockHandler
   */
  protected MockHandler $responses;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Only the class is needed: enabling the module would require its whole
    // dependency chain.
    $this->classLoader->addPsr4('Drupal\\vactory_content_package\\', dirname(__DIR__, 3) . '/src');
    $this->installEntitySchema('file');
    $this->installEntitySchema('user');
    $this->installSchema('file', ['file_usage']);
    $this->responses = new MockHandler();
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($this->responses)]));
    $directory = 'public://remote';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
  }

  /**
   * The file is saved as a managed file named after the URL, then renamed.
   *
   * @covers ::retrieve
   */
  public function testRetrieveSavesManagedFile(): void {
    $this->responses->append(new Response(200, [], 'first'), new Response(200, [], 'second'));

    $file = RemoteFileRetriever::retrieve('https://example.com/media/photo.jpg?itok=1', 'public://remote');
    $this->assertInstanceOf(FileInterface::class, $file);
    $this->assertSame('public://remote/photo.jpg', $file->getFileUri());
    $this->assertSame('first', file_get_contents($file->getFileUri()));
    $this->assertFalse($file->isNew());

    $again = RemoteFileRetriever::retrieve('https://example.com/media/photo.jpg', 'public://remote');
    $this->assertSame('public://remote/photo_0.jpg', $again->getFileUri(), 'An existing file is not replaced.');
    $this->assertSame('second', file_get_contents($again->getFileUri()));
  }

  /**
   * An HTTP error gives FALSE and a message, and no file.
   *
   * @covers ::retrieve
   */
  public function testHttpErrorReturnsFalse(): void {
    $this->responses->append(new Response(404));

    $this->assertFalse(RemoteFileRetriever::retrieve('https://example.com/missing.jpg', 'public://remote'));
    $this->assertNotEmpty(\Drupal::messenger()->messagesByType('error'));
    $this->assertFileDoesNotExist('public://remote/missing.jpg');
  }

}
