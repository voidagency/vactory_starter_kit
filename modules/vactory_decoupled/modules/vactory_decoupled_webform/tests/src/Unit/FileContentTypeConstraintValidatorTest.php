<?php

namespace Drupal\Tests\vactory_decoupled_webform\Unit;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled_webform\Plugin\Validation\Constraint\FileContentTypeConstraint;
use Drupal\vactory_decoupled_webform\Plugin\Validation\Constraint\FileContentTypeConstraintValidator;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Type detected from the content against the extension of the file.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_webform\Plugin\Validation\Constraint\FileContentTypeConstraintValidator
 * @group vactory_decoupled_webform
 */
class FileContentTypeConstraintValidatorTest extends UnitTestCase {

  /**
   * A file on disk, whatever its content: the detected type is given.
   *
   * @var string
   */
  protected string $path;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->path = tempnam(sys_get_temp_dir(), 'vactory_upload');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    @unlink($this->path);
    parent::tearDown();
  }

  /**
   * Detected type and extension, and whether the file is accepted.
   */
  public static function providerTypes(): array {
    return [
      'png' => ['image/png', 'photo.png', TRUE],
      'jpg' => ['image/jpeg', 'photo.JPG', TRUE],
      'pdf' => ['application/pdf', 'report.pdf', TRUE],
      'csv detected as plain text' => ['text/plain', 'list.csv', TRUE],
      'docx detected as zip' => ['application/zip', 'letter.docx', TRUE],
      'doc detected as OLE' => ['application/CDFV2', 'letter.doc', TRUE],
      'zip' => ['application/zip', 'archive.zip', TRUE],
      'exe' => ['application/x-dosexec', 'tool.exe', TRUE],
      'empty file' => ['application/x-empty', 'notes.txt', TRUE],
      'extension without known type' => ['text/html', 'drawing.xyz123', TRUE],
      'text as png' => ['text/plain', 'photo.png', FALSE],
      'image as pdf' => ['image/png', 'report.pdf', FALSE],
      'html as txt' => ['text/html', 'notes.txt', FALSE],
      'zip as png' => ['application/zip', 'photo.png', FALSE],
      'no extension' => ['image/png', 'photo', FALSE],
      'type not detected' => [NULL, 'photo.png', FALSE],
    ];
  }

  /**
   * @covers ::validate
   * @dataProvider providerTypes
   */
  public function testValidate(?string $detected, string $filename, bool $accepted): void {
    $file_system = $this->createMock(FileSystemInterface::class);
    $file_system->method('realpath')->willReturn($this->path);
    // Drupal's guesser adds nothing here: the known types come from Symfony.
    $extension_guesser = $this->createMock(MimeTypeGuesserInterface::class);
    $extension_guesser->method('guessMimeType')->willReturn('application/octet-stream');
    $content_guesser = $this->createMock(MimeTypeGuesserInterface::class);
    $content_guesser->method('isGuesserSupported')->willReturn(TRUE);
    if ($detected === NULL) {
      $content_guesser->method('guessMimeType')->willThrowException(new \RuntimeException('Unreadable'));
    }
    else {
      $content_guesser->method('guessMimeType')->willReturn($detected);
    }

    $file = $this->createMock(FileInterface::class);
    $file->method('getFilename')->willReturn($filename);
    $file->method('getFileUri')->willReturn('temporary://upload');

    $context = $this->createMock(ExecutionContextInterface::class);
    $context->expects($accepted ? $this->never() : $this->once())->method('addViolation');

    $validator = new FileContentTypeConstraintValidator($file_system, $extension_guesser, new NullLogger(), $content_guesser);
    $validator->initialize($context);
    $validator->validate($file, new FileContentTypeConstraint());
  }

}
