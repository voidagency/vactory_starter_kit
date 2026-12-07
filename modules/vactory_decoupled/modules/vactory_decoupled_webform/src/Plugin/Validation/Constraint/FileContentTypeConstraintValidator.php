<?php

namespace Drupal\vactory_decoupled_webform\Plugin\Validation\Constraint;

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
 * formats (plain text, zip, OLE): they are accepted for the formats they
 * carry. An extension with no known type is not checked.
 */
class FileContentTypeConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * Types of an empty file.
   */
  const EMPTY_TYPES = ['application/x-empty', 'inode/x-empty'];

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
    'text/plain' => ['text/', 'application/json', 'application/xml'],
    'application/zip' => [
      'application/vnd.openxmlformats-officedocument.',
      'application/vnd.oasis.opendocument.',
      'application/vnd.ms-',
      'application/epub+zip',
    ],
    'application/x-ole-storage' => self::OLE_TYPES,
    'application/CDFV2' => self::OLE_TYPES,
    'application/vnd.ms-office' => self::OLE_TYPES,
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
      $container->get('logger.factory')->get('vactory_decoupled_webform'),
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
    $detected = $this->detectType($value);
    if ($detected !== NULL && $this->matches($detected, $extension)) {
      return;
    }
    $this->logger->notice('Upload refused: content of type @detected for the extension @extension.', [
      '@detected' => $detected ?? 'unknown',
      '@extension' => $extension,
    ]);
    $this->context->addViolation($constraint->message, ['%extension' => $extension]);
  }

  /**
   * The MIME type detected from the content of the file.
   *
   * @return string|null
   *   The type, or NULL when it cannot be detected.
   */
  protected function detectType(FileInterface $file): ?string {
    $path = $this->fileSystem->realpath($file->getFileUri()) ?: $file->getFileUri();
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
      || $this->isCarriedBy($detected, $expected);
  }

  /**
   * Whether a generic container type carries one of the expected formats.
   */
  protected function isCarriedBy(string $detected, array $expected): bool {
    foreach (static::CONTAINER_TYPES[$detected] ?? [] as $prefix) {
      foreach ($expected as $type) {
        if (str_starts_with($type, $prefix)) {
          return TRUE;
        }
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
