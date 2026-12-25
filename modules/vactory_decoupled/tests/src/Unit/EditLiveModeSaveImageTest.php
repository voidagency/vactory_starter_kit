<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Upload\FileUploadHandlerInterface;
use Drupal\file\Upload\FileUploadResult;
use Drupal\file\Upload\UploadedFileInterface;
use Drupal\locale\StringDatabaseStorage;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\Controller\EditLiveMode;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\File\Exception\FileWriteException;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\File\Exception\IniSizeFileException;
use Symfony\Component\HttpFoundation\File\Exception\PartialFileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Upload errors of the live mode image.
 *
 * Drupal 10.3 to 10.6 throw on an upload error (file larger than PHP allows,
 * partial upload) unless handleFileUpload() gets $throw = FALSE; Drupal 11 has
 * no such argument and always returns the violations. The handler here acts
 * as the one of Drupal 10.6 (Redmine #73379).
 *
 * @group vactory_decoupled
 */
class EditLiveModeSaveImageTest extends UnitTestCase {

  /**
   * An upload error answers 400 with the message, on Drupal 10 as on 11.
   */
  public function testUploadErrorAnswersBadRequest(): void {
    $handler = new class() implements FileUploadHandlerInterface {

      /**
       * The $throw argument received.
       */
      public ?bool $throw = NULL;

      /**
       * {@inheritdoc}
       */
      public function handleFileUpload(UploadedFileInterface $uploadedFile, array $validators = [], string $destination = 'temporary://', $fileExists = NULL, bool $throw = TRUE): FileUploadResult {
        $this->throw = $throw;
        if ($throw) {
          throw new IniSizeFileException('The file exceeds the upload limit.');
        }
        $result = new FileUploadResult();
        $result->addViolation(new ConstraintViolation('The file exceeds the upload limit.', NULL, [], NULL, '', NULL));
        return $result;
      }

    };
    $controller = new EditLiveMode(
      $this->createMock(StringDatabaseStorage::class),
      $this->createMock(FileSystemInterface::class),
      $handler,
    );
    $path = tempnam(sys_get_temp_dir(), 'live-mode-');
    $file = new UploadedFile($path, 'big.png', NULL, UPLOAD_ERR_INI_SIZE, TRUE);

    $response = (fn() => $this->saveImage($file))->call($controller);
    unlink($path);

    $this->assertFalse($handler->throw);
    $this->assertInstanceOf(JsonResponse::class, $response);
    $this->assertSame(400, $response->getStatusCode());
    $this->assertSame(['error' => 'The file exceeds the upload limit.'], json_decode($response->getContent(), TRUE));
  }

  /**
   * Exceptions of the upload handler and the answer they get.
   */
  public static function providerHandlerExceptions(): array {
    return [
      'refused by PHP' => [
        new PartialFileException('The file was only partially uploaded.'),
        400,
        'The file was only partially uploaded.',
        0,
      ],
      'not written' => [
        new FileWriteException('Could not move uploaded file.'),
        500,
        'The file could not be saved.',
        1,
      ],
    ];
  }

  /**
   * An upload refused by PHP is a 400; a file not written is a logged 500.
   */
  #[DataProvider('providerHandlerExceptions')]
  public function testHandlerException(\Exception $exception, int $status, string $error, int $logged): void {
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->exactly($logged))->method('error');
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $factory);
    \Drupal::setContainer($container);

    $handler = $this->createMock(FileUploadHandlerInterface::class);
    $handler->method('handleFileUpload')->willThrowException($exception);
    $controller = new EditLiveMode(
      $this->createMock(StringDatabaseStorage::class),
      $this->createMock(FileSystemInterface::class),
      $handler,
    );
    $path = tempnam(sys_get_temp_dir(), 'live-mode-');
    $file = new UploadedFile($path, 'photo.png', NULL, UPLOAD_ERR_OK, TRUE);

    $response = (fn() => $this->saveImage($file))->call($controller);
    unlink($path);

    $this->assertSame($status, $response->getStatusCode());
    $this->assertSame(['error' => $error], json_decode($response->getContent(), TRUE));
  }

}
