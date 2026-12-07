<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_core\Plugin\Validation\Constraint\FileContentTypeConstraint;
use Drupal\vactory_core\Plugin\Validation\Constraint\FileContentTypeConstraintValidator;
use Psr\Log\NullLogger;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Type detected from the content against the extension of the file.
 *
 * @coversDefaultClass \Drupal\vactory_core\Plugin\Validation\Constraint\FileContentTypeConstraintValidator
 * @group vactory_core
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
      'jpeg named png' => ['image/jpeg', 'photo.png', TRUE],
      'webp' => ['image/webp', 'photo.webp', TRUE],
      'avif' => ['image/avif', 'photo.avif', TRUE],
      'svg' => ['image/svg+xml', 'logo.svg', TRUE],
      'mp4' => ['video/mp4', 'clip.mp4', TRUE],
      'sound-only mp4' => ['audio/mp4', 'clip.mp4', TRUE],
      'mp3' => ['audio/mpeg', 'song.mp3', TRUE],
      'xlsx detected as zip' => ['application/zip', 'table.xlsx', TRUE],
      'odt' => ['application/vnd.oasis.opendocument.text', 'letter.odt', TRUE],
      'json detected as plain text' => ['text/plain', 'data.json', TRUE],
      'ics detected as plain text' => ['text/plain', 'event.ics', TRUE],
      'vcf' => ['text/vcard', 'card.vcf', TRUE],
      'eps' => ['application/postscript', 'logo.eps', TRUE],
      'ai detected as pdf' => ['application/pdf', 'logo.ai', TRUE],
      'text as png' => ['text/plain', 'photo.png', FALSE],
      'svg as png' => ['image/svg+xml', 'photo.png', FALSE],
      'image as mp4' => ['image/png', 'clip.mp4', FALSE],
      'image as pdf' => ['image/png', 'report.pdf', FALSE],
      'html as txt' => ['text/html', 'notes.txt', TRUE],
      'csv seen as Algol 68' => ['text/x-Algol68', 'list.csv', TRUE],
      'txt seen as C' => ['text/x-c', 'notes.txt', TRUE],
      'txt seen as assembler' => ['text/x-asm', 'notes.txt', TRUE],
      'txt seen as Java' => ['text/x-java', 'notes.txt', TRUE],
      'json seen as C' => ['text/x-c', 'data.json', TRUE],
      'xml seen as plain text' => ['text/plain', 'data.xml', TRUE],
      'ics seen as C' => ['text/x-c', 'event.ics', TRUE],
      'vcf seen as plain text' => ['text/plain', 'card.vcf', TRUE],
      'svg seen as xml' => ['text/xml', 'logo.svg', TRUE],
      'eps with preview' => ['image/x-eps', 'logo.eps', TRUE],
      'ai seen as postscript' => ['application/postscript', 'logo.ai', TRUE],
      'm4a' => ['audio/x-m4a', 'song.m4a', TRUE],
      'UTF-16 csv without BOM' => [
        'application/octet-stream',
        'list.csv',
        TRUE,
        'utf16',
      ],
      'UTF-16 txt without BOM' => [
        'application/octet-stream',
        'notes.txt',
        TRUE,
        'utf16',
      ],
      'unknown binary as csv' => [
        'application/octet-stream',
        'list.csv',
        FALSE,
        "\x00\x00\x00\x00",
      ],
      'unknown binary as png' => [
        'application/octet-stream',
        'photo.png',
        FALSE,
        'utf16',
      ],
      'unknown binary as pdf' => [
        'application/octet-stream',
        'report.pdf',
        FALSE,
        'utf16',
      ],
      'source code as png' => ['text/x-c', 'photo.png', FALSE],
      'source code as jpg' => ['text/x-java', 'photo.jpg', FALSE],
      'text as pdf' => ['text/plain', 'report.pdf', FALSE],
      'text as docx' => ['text/plain', 'letter.docx', FALSE],
      'text as svg' => ['text/plain', 'logo.svg', FALSE],
      'eps as png' => ['image/x-eps', 'photo.png', FALSE],
      'zip as png' => ['application/zip', 'photo.png', FALSE],
      'no extension' => ['image/png', 'photo', FALSE],
      'type not detected' => [NULL, 'photo.png', FALSE],
    ];
  }

  /**
   * @covers ::validate
   * @dataProvider providerTypes
   */
  public function testValidate(?string $detected, string $filename, bool $accepted, string $body = ''): void {
    if ($body === 'utf16') {
      $body = mb_convert_encoding("nom;ville\nAmal;Rabat\nSalma;Fès\n", 'UTF-16LE', 'UTF-8');
    }
    file_put_contents($this->path, $body);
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
