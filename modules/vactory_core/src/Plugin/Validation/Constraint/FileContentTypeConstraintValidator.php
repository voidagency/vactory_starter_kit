<?php

namespace Drupal\vactory_core\Plugin\Validation\Constraint;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\FileInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mime\FileinfoMimeTypeGuesser;
use Symfony\Component\Mime\MimeTypeGuesserInterface;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;

/**
 * Validates the VactoryFileContentType constraint.
 *
 * The type detected from the content must be one of the types known for the
 * file extension. Some detected types are generic containers of several
 * formats (zip, OLE): they are accepted for the formats they carry. Any
 * text is accepted for a text format (txt, csv, json, xml, ics, vcf...),
 * UTF-16 text included. A bitmap image is accepted for any bitmap image
 * extension, audio or video for any audio or video extension. An extension
 * with no known type is not checked.
 */
class FileContentTypeConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * Types of an empty file.
   */
  const EMPTY_TYPES = ['application/x-empty', 'inode/x-empty'];

  /**
   * Image types that are not bitmap images (text, scriptable, documents).
   */
  const NOT_BITMAP_TYPES = [
    'image/svg+xml',
    'image/svg+xml-compressed',
    'image/svg',
    'image/pdf',
    'image/x-eps',
    'image/eps',
  ];

  /**
   * Application types of text formats (any text/* type is one).
   */
  const TEXT_APPLICATION_TYPES = [
    'application/json',
    'application/xml',
    'application/csv',
  ];

  /**
   * Binary formats: pictures, sound, video, fonts, documents, archives.
   */
  const BINARY_TYPES = '@^(image|audio|video|font|model)/|^application/(pdf|msword|zip|octet-stream)|vnd\.ms-|openxmlformats|opendocument@';

  /**
   * Bytes read to recognize a UTF-16 text.
   */
  const UTF16_SAMPLE = 65536;

  /**
   * Prefixes of the formats stored in an OLE container (Office 97-2003).
   */
  const OLE_TYPES = [
    'application/msword',
    'application/vnd.ms-',
    'application/vnd.visio',
  ];

  /**
   * Generic detected types, with the prefixes of the types they may carry.
   */
  const CONTAINER_TYPES = [
    'application/zip' => [
      'application/vnd.openxmlformats-officedocument.',
      'application/vnd.oasis.opendocument.',
      'application/vnd.ms-',
      'application/epub+zip',
    ],
    'application/x-ole-storage' => self::OLE_TYPES,
    'application/CDFV2' => self::OLE_TYPES,
    'application/vnd.ms-office' => self::OLE_TYPES,
    // Illustrator files saved with PDF compatibility.
    'application/pdf' => ['application/postscript', 'application/illustrator'],
    'text/xml' => ['image/svg+xml'],
    'application/xml' => ['image/svg+xml'],
  ];

  /**
   * Constructs the validator.
   *
   * @param \Drupal\Core\File\FileSystemInterface $fileSystem
   *   The file system.
   * @param \Symfony\Component\Mime\MimeTypeGuesserInterface $extensionGuesser
   *   Drupal's MIME type guesser, from the file name.
   * @param \Psr\Log\LoggerInterface $logger
   *   The logger.
   * @param \Symfony\Component\Mime\MimeTypeGuesserInterface|null $contentGuesser
   *   The guesser of the type of the content; fileinfo by default.
   */
  public function __construct(
    protected FileSystemInterface $fileSystem,
    protected MimeTypeGuesserInterface $extensionGuesser,
    protected LoggerInterface $logger,
    protected ?MimeTypeGuesserInterface $contentGuesser = NULL,
  ) {
    $this->contentGuesser ??= new FileinfoMimeTypeGuesser();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('file_system'),
      $container->get('file.mime_type.guesser'),
      $container->get('logger.factory')->get('vactory_core'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof FileInterface) {
      throw new UnexpectedTypeException($value, FileInterface::class);
    }
    if (!$constraint instanceof FileContentTypeConstraint) {
      throw new UnexpectedTypeException($constraint, FileContentTypeConstraint::class);
    }

    $extension = mb_strtolower(pathinfo($value->getFilename(), PATHINFO_EXTENSION));
    $path = $this->fileSystem->realpath($value->getFileUri()) ?: $value->getFileUri();
    $detected = $this->detectType($path);
    if ($detected === 'application/octet-stream' && $this->isText($this->expectedTypes($extension))) {
      // Fileinfo does not recognize UTF-16 text without byte order mark.
      $detected = $this->detectUtf16Text($path) ?? $detected;
    }
    if ($detected !== NULL && $this->matches($detected, $extension)) {
      return;
    }
    $this->logger->notice('File refused: content of type @detected for the extension @extension (@filename).', [
      '@detected' => $detected ?? 'unknown',
      '@extension' => $extension,
      '@filename' => $value->getFilename(),
    ]);
    $this->context->addViolation($constraint->message, ['%extension' => $extension]);
  }

  /**
   * The MIME type detected from the content of the file.
   *
   * @param string $path
   *   The local path of the file.
   *
   * @return string|null
   *   The type, or NULL when it cannot be detected.
   */
  protected function detectType(string $path): ?string {
    if (!$this->contentGuesser->isGuesserSupported() || !is_file($path)) {
      return NULL;
    }
    try {
      return $this->contentGuesser->guessMimeType($path);
    }
    catch (\Exception $e) {
      return NULL;
    }
  }

  /**
   * The text type of a UTF-16 file, read as UTF-8.
   *
   * @param string $path
   *   The local path of the file.
   *
   * @return string|null
   *   The text type, or NULL when the file is not UTF-16 text.
   */
  protected function detectUtf16Text(string $path): ?string {
    $sample = (string) file_get_contents($path, FALSE, NULL, 0, static::UTF16_SAMPLE);
    $sample = substr($sample, 0, strlen($sample) - strlen($sample) % 2);
    foreach (['UTF-16LE', 'UTF-16BE'] as $encoding) {
      if ($sample !== '' && mb_check_encoding($sample, $encoding)) {
        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer(mb_convert_encoding($sample, 'UTF-8', $encoding));
        if (is_string($type) && str_starts_with($type, 'text/')) {
          return $type;
        }
      }
    }
    return NULL;
  }

  /**
   * Whether the types known for an extension are those of a text format.
   *
   * One of them is a text type, and none is a binary one: an extension also
   * known for a binary format (ico, ts, dot...) is not a text format.
   *
   * @param string[] $types
   *   MIME types.
   */
  protected function isText(array $types): bool {
    $text = FALSE;
    foreach ($types as $type) {
      if (preg_match(static::BINARY_TYPES, $type)) {
        return FALSE;
      }
      $text = $text || str_starts_with($type, 'text/') || in_array($type, static::TEXT_APPLICATION_TYPES, TRUE)
        || preg_match('@^application/[^/]+\+(json|xml)$@', $type);
    }
    return $text;
  }

  /**
   * Whether a detected type is consistent with a file extension.
   */
  protected function matches(string $detected, string $extension): bool {
    if ($extension === '') {
      return FALSE;
    }
    $expected = $this->expectedTypes($extension);
    return in_array($detected, static::EMPTY_TYPES, TRUE)
      // No known type for this extension: nothing to compare with.
      || $expected === []
      || in_array($detected, $expected, TRUE)
      || in_array($extension, MimeTypes::getDefault()->getExtensions($detected), TRUE)
      // Source code, markup, data: any text is accepted for a text format,
      // never for a binary one.
      || (str_starts_with($detected, 'text/') && $this->isText($expected))
      || $this->isCarriedBy($detected, $expected)
      || $this->sameMediaFamily($detected, $expected);
  }

  /**
   * Whether a generic container type carries one of the expected formats.
   */
  protected function isCarriedBy(string $detected, array $expected): bool {
    foreach (static::CONTAINER_TYPES[$detected] ?? [] as $prefix) {
      if ($this->hasPrefix($expected, $prefix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether one of the types starts with the prefix.
   */
  protected function hasPrefix(array $types, string $prefix): bool {
    foreach ($types as $type) {
      if (str_starts_with($type, $prefix)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Whether the detected type is a picture, sound or video, as expected.
   *
   * A JPEG photo named .png, or a sound-only MP4, is common and harmless:
   * a bitmap image is accepted for a bitmap image extension, and audio or
   * video for an audio or video extension.
   */
  protected function sameMediaFamily(string $detected, array $expected): bool {
    $bitmap = fn(string $type): bool => str_starts_with($type, 'image/') && !in_array($type, static::NOT_BITMAP_TYPES, TRUE);
    $av = fn(string $type): bool => str_starts_with($type, 'audio/') || str_starts_with($type, 'video/');
    foreach ([$bitmap, $av] as $family) {
      if ($family($detected) && array_filter($expected, $family)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The MIME types known for an extension, by Drupal and by Symfony.
   *
   * @return string[]
   *   The types, without the generic application/octet-stream.
   */
  protected function expectedTypes(string $extension): array {
    $types = MimeTypes::getDefault()->getMimeTypes($extension);
    $types[] = $this->extensionGuesser->guessMimeType('file.' . $extension);
    return array_values(array_diff(array_unique(array_filter($types)), ['application/octet-stream']));
  }

}
