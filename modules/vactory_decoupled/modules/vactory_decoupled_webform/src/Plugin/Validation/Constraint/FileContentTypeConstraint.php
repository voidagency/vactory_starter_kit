<?php

namespace Drupal\vactory_decoupled_webform\Plugin\Validation\Constraint;

use Symfony\Component\Validator\Constraint;

/**
 * Checks that the content of a file matches its extension.
 *
 * The type is detected from the file content (fileinfo), not from its name.
 *
 * @Constraint(
 *   id = "VactoryFileContentType",
 *   label = @Translation("File content type matches its extension", context = "Validation"),
 *   type = "file"
 * )
 */
class FileContentTypeConstraint extends Constraint {

  /**
   * The message shown when the content does not match the extension.
   *
   * @var string
   */
  public $message = 'The content of the file does not match its extension %extension.';

}
