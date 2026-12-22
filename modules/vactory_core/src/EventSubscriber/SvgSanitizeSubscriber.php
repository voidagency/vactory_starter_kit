<?php

namespace Drupal\vactory_core\EventSubscriber;

use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\file\FileInterface;
use Drupal\file\Validation\FileValidationEvent;
use enshrined\svgSanitize\Sanitizer;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Validator\ConstraintViolation;

/**
 * Sanitizes every uploaded SVG file.
 *
 * An SVG is a document, not only an image: the content of each new SVG file
 * is rewritten by enshrined/svg-sanitize (allowlist of tags and attributes,
 * remote references removed) before the file is moved to its destination.
 * An SVG that cannot be parsed is refused. Runs on every validation of a new
 * file by the core file validator, like FileContentTypeSubscriber, and after
 * it: a file already refused is not touched.
 *
 * Disabled for a site by $settings['vactory_core_svg_sanitize'] = FALSE in
 * settings.php.
 */
class SvgSanitizeSubscriber implements EventSubscriberInterface {

  use StringTranslationTrait;

  /**
   * Name of the setting that disables the sanitization.
   */
  const SETTING = 'vactory_core_svg_sanitize';

  /**
   * The vactory_core logger.
   */
  protected LoggerInterface $logger;

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\Logger\LoggerChannelFactoryInterface $loggerFactory
   *   The logger factory.
   */
  public function __construct(LoggerChannelFactoryInterface $loggerFactory) {
    $this->logger = $loggerFactory->get('vactory_core');
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After FileContentTypeSubscriber (priority 0).
    return [FileValidationEvent::class => ['onFileValidation', -10]];
  }

  /**
   * Rewrites the uploaded SVG with its sanitized content.
   */
  public function onFileValidation(FileValidationEvent $event): void {
    $file = $event->file;
    if (Settings::get(static::SETTING, TRUE) === FALSE || !$file->isNew() || count($event->violations) > 0 || !$this->isSvg($file)) {
      return;
    }
    $uri = $file->getFileUri();
    $dirty = @file_get_contents($uri);
    $sanitizer = new Sanitizer();
    $sanitizer->removeRemoteReferences(TRUE);
    $clean = $dirty === FALSE ? FALSE : $sanitizer->sanitize($dirty);
    if ($clean === FALSE || @file_put_contents($uri, $clean) === FALSE) {
      $this->logger->notice('SVG file refused: it cannot be sanitized (@filename).', ['@filename' => $file->getFilename()]);
      $this->addViolation($event, $this->t('The SVG file %filename cannot be read as a valid SVG image.', ['%filename' => $file->getFilename()], ['context' => '_FRONTEND']));
      return;
    }
    $file->setSize(strlen($clean));
    $issues = $sanitizer->getXmlIssues();
    if ($issues) {
      $this->logger->notice('SVG file sanitized: @count element(s) or attribute(s) removed (@filename).', [
        '@count' => count($issues),
        '@filename' => $file->getFilename(),
      ]);
    }
  }

  /**
   * Whether the file is an SVG, by its name or its MIME type.
   */
  protected function isSvg(FileInterface $file): bool {
    return strtolower(pathinfo($file->getFilename() ?? '', PATHINFO_EXTENSION)) === 'svg'
      || strtolower(pathinfo($file->getFileUri() ?? '', PATHINFO_EXTENSION)) === 'svg'
      || $file->getMimeType() === 'image/svg+xml';
  }

  /**
   * Adds a violation on the file.
   */
  protected function addViolation(FileValidationEvent $event, $message): void {
    $event->violations->add(new ConstraintViolation((string) $message, NULL, [], $event->file, '', $event->file));
  }

}
