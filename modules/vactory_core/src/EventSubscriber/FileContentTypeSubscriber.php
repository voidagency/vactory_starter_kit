<?php

namespace Drupal\vactory_core\EventSubscriber;

use Drupal\Core\Site\Settings;
use Drupal\Core\TypedData\TypedDataManagerInterface;
use Drupal\Core\Validation\ConstraintManager;
use Drupal\file\Validation\FileValidationEvent;
use Drupal\vactory_core\Plugin\Validation\Constraint\FileContentTypeConstraint;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Checks the content type of every uploaded file.
 *
 * The VactoryFileContentType constraint is added to each validation of a new
 * file by the core file validator: form uploads (managed_file, file and image
 * fields, media, webforms) and REST uploads. Files already saved
 * (validated again when their entity is saved) are not checked.
 *
 * Disabled for a site by $settings['vactory_core_file_content_check'] = FALSE
 * in settings.php.
 */
class FileContentTypeSubscriber implements EventSubscriberInterface {

  /**
   * Name of the setting that disables the check.
   */
  const SETTING = 'vactory_core_file_content_check';

  /**
   * Constructs the subscriber.
   *
   * @param \Drupal\Core\Validation\ConstraintManager $constraintManager
   *   The validation constraint manager.
   * @param \Drupal\Core\TypedData\TypedDataManagerInterface $typedDataManager
   *   The typed data manager, for its validator.
   */
  public function __construct(
    protected ConstraintManager $constraintManager,
    protected TypedDataManagerInterface $typedDataManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [FileValidationEvent::class => 'onFileValidation'];
  }

  /**
   * Adds the violations of the content type check.
   */
  public function onFileValidation(FileValidationEvent $event): void {
    if (Settings::get(static::SETTING, TRUE) === FALSE || !$event->file->isNew()) {
      return;
    }
    // A file already refused (by another validator, or by the constraint
    // listed in the validators) is not checked again.
    if (count($event->violations) > 0) {
      return;
    }
    $constraint = $this->constraintManager->create('VactoryFileContentType', []);
    assert($constraint instanceof FileContentTypeConstraint);
    $violations = $this->typedDataManager->getValidator()->validate($event->file->getTypedData(), $constraint);
    $event->violations->addAll($violations);
  }

}
