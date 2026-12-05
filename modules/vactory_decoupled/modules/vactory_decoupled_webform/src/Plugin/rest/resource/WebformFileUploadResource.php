<?php

namespace Drupal\vactory_decoupled_webform\Plugin\rest\resource;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Crypt;
use Drupal\Component\Utility\Environment;
use Drupal\Core\File\Event\FileUploadSanitizeNameEvent;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\file\Entity\File;
use Drupal\file\Plugin\rest\resource\FileUploadResource;
use Drupal\file\Upload\ContentDispositionFilenameParser;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\Plugin\WebformElement\WebformManagedFileBase;
use Drupal\webform\WebformSubmissionForm;
use Symfony\Component\HttpFoundation\File\Exception\CannotWriteFileException;
use Symfony\Component\HttpFoundation\File\Exception\NoFileException;
use Symfony\Component\HttpFoundation\File\Exception\UploadException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Drupal\rest\ModifiedResourceResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * Creates a resource for webform file uploads.
 *
 * @RestResource(
 *   id = "vactory_decoupled_webform_rest_file_upload",
 *   label = @Translation("Vactory Webform File Upload"),
 *   serialization_class = "",
 *   uri_paths = {
 *     "create" = "/webform_rest/{webform_id}/upload/{field_name}"
 *   }
 * )
 */
class WebformFileUploadResource extends FileUploadResource {

  /**
   * Creates a file from an endpoint.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The current request.
   * @param string $webform_id
   *   The webform ID.
   * @param string $field_name
   *   The field name.
   * @param string $placeholder
   *   An unused placeholder to maintain compatibility with the parent method.
   *
   * @return \Drupal\rest\ModifiedResourceResponse
   *   The HTTP response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   *   Throws HttpException in case of error.
   */
  public function post(Request $request, $webform_id, $field_name, $placeholder = '') {
    // Check for a valid webform.
    $webform = Webform::load($webform_id);
    if (!$webform) {
      throw new BadRequestHttpException('Invalid webform_id value.');
    }

    // Check webform is open.
    $is_open = WebformSubmissionForm::isOpen($webform);

    if (!$is_open) {
      throw new AccessDeniedHttpException(
        'This webform is closed, or too many submissions have been made.'
      );
    }

    $filename = ContentDispositionFilenameParser::parseFilename($request);

    $element = $webform->getElement($field_name);
    if (!$element || !$this->getElementPlugin($element) instanceof WebformManagedFileBase) {
      throw new BadRequestHttpException('Invalid field_name value: not a file element.');
    }

    $webform_submission = WebformSubmission::create([
      'webform_id' => $webform->id(),
    ]);

    // Prepare upload location and validators for the element.
    $element_plugin = $this->getElementPlugin($element);
    $element_plugin->prepare($element, $webform_submission);

    $destination = $element['#upload_location'];

    // Check the destination file path is writable.
    if (!\Drupal::service('file_system')
      ->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY)) {
      throw new HttpException(500, 'Destination file path is not writable');
    }

    $validators = $this->getElementValidators($element);

    $prepared_filename = uniqid() . '-' . $this->sanitizeFilename($filename, $validators);

    // Create the file.
    if (substr($destination, -1) === '/') {
      $file_uri = "{$destination}{$prepared_filename}";
    }
    else {
      $file_uri = "{$destination}/{$prepared_filename}";
    }

    $temp_file_path = $this->writeUploadToTemporaryFile();

    // This will take care of altering $file_uri if a file already exists.
    \Drupal::service('file_system')
      ->getDestinationFilename($temp_file_path, FileExists::Rename);

    // Lock based on the prepared file URI.
    $lock_id = 'file:rest:' . Crypt::hashBase64($file_uri);
    $lock = \Drupal::lock();

    if (!$lock->acquire($lock_id)) {
      throw new HttpException(503, sprintf('File "%s" is already locked for writing', $file_uri), NULL, ['Retry-After' => 1]);
    }

    // Begin building file entity.
    $file = File::create([]);
    $file->setOwnerId(\Drupal::currentUser()->id());
    $file->setFilename($filename);
    $file->setMimeType(\Drupal::service("file.mime_type.guesser")->guessMimeType($prepared_filename));
    $file->setFileUri($file_uri);
    // Set the size. This is done in File::preSave() but we validate the file
    // before it is saved.
    $file->setSize(@filesize($temp_file_path));

    // Validate the file entity against entity-level validation and
    // field-level validators.
    try {
      $this->resourceValidate($file);
    }
    catch (UnprocessableEntityHttpException $e) {
      $lock->release($lock_id);
      throw $e;
    }
    $violations = $this->fileValidator->validate($file, $validators);
    if ($violations->count() > 0) {
      $lock->release($lock_id);
      $errors = [];
      foreach ($violations as $violation) {
        $errors[] = PlainTextOutput::renderFromHtml($violation->getMessage());
      }
      throw new UnprocessableEntityHttpException("Unprocessable Entity: file validation failed.\n" . implode("\n", $errors));
    }

    // Move the file to the correct location after validation. Use
    // FILE_EXISTS_ERROR as the file location has already been
    // determined above in file_unmanaged_prepare().
    if (!\Drupal::service('file_system')
      ->move($temp_file_path, $file_uri, FileExists::Error)) {
      throw new HttpException(500, 'Temporary file could not be moved to file location');
    }

    $file->save();

    $previewInfos = \Drupal::service('vactory_private_files_decoupled')
      ->generatePrivateFileUrl($file);

    $lock->release($lock_id);

    // Build optimized response with only required fields.
    // This maintains compatibility with frontend while reducing payload size.
    $optimizedFileData = [
      'fid' => [['value' => (int) $file->id()]],
      'filename' => [['value' => $file->getFilename()]],
      'filemime' => [['value' => $file->getMimeType()]],
      'filesize' => [['value' => (int) $file->getSize()]],
    ];

    // Extract only _default from preview if available.
    $optimizedPreview = [];
    if (isset($previewInfos['_default'])) {
      $optimizedPreview['_default'] = $previewInfos['_default'];
    }

    $preview_enabled = isset($element['#file_preview']);

    // 201 Created responses return the newly created entity in the response
    // body. These responses are not cacheable, so we add no cacheability
    // metadata here.
    return new ModifiedResourceResponse([
      'fid' => $optimizedFileData['fid'],
      'file' => $optimizedFileData,
      'preview' => $preview_enabled ? $optimizedPreview : '',
    ], 201);

  }

  /**
   * Sanitizes the client file name, as core does for uploaded files.
   *
   * Dispatches FileUploadSanitizeNameEvent (transliteration, extension
   * munging) with the allowed extensions of the element.
   */
  protected function sanitizeFilename(string $filename, array $validators): string {
    $extensions = $validators['FileExtension']['extensions'] ?? '';
    $event = new FileUploadSanitizeNameEvent($filename, $extensions);
    \Drupal::service('event_dispatcher')->dispatch($event);
    return $event->getFilename();
  }

  /**
   * Streams the request body to a temporary file.
   *
   * @return string
   *   The temporary file path.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   *   When the input cannot be read or the temporary file cannot be written.
   */
  protected function writeUploadToTemporaryFile(): string {
    try {
      return $this->inputStreamFileWriter->writeStreamToFile();
    }
    catch (UploadException $e) {
      $this->logger->error('Input data could not be read');
      throw new HttpException(500, 'Input file data could not be read', $e);
    }
    catch (CannotWriteFileException $e) {
      $this->logger->error('Temporary file data for could not be written');
      throw new HttpException(500, 'Temporary file data could not be written', $e);
    }
    catch (NoFileException $e) {
      $this->logger->error('Temporary file could not be opened for file upload');
      throw new HttpException(500, 'Temporary file could not be opened', $e);
    }
  }

  /**
   * Retrieves the upload validators for an element.
   *
   * Based on \Drupal\file\Plugin\Field\FieldType\FileItem as there is no
   * entity instance available here, completed with the validators prepared
   * by the webform element plugin.
   *
   * @param array $element
   *   The element for which to get validators.
   *
   * @return array
   *   An array of file validation constraints suitable for passing to the
   *   'file.validator' service.
   */
  protected function getElementValidators(array $element) {
    $validators = [
      // Add in our check of the file name length.
      'FileNameLength' => [],
    ];

    // Cap the upload size according to the PHP limit.
    $max_filesize = Bytes::toNumber(Environment::getUploadMaxSize());
    if (!empty($element["#max_filesize"])) {
      $max_filesize = min($max_filesize, Bytes::toNumber($element['#max_filesize'] * 1024 * 1024));
    }

    // There is always a file size limit due to the PHP server limit.
    $validators['FileSizeLimit'] = ['fileLimit' => $max_filesize];

    // Add the extension check if necessary.
    if (!empty($element['#file_extensions'])) {
      $validators['FileExtension'] = ['extensions' => $element['#file_extensions']];
    }

    // Apply the validators computed by the webform element plugin
    // (WebformManagedFileBase::prepare()): they include webform's default
    // allowed extensions when the element does not set #file_extensions.
    if (!empty($element['#upload_validators'])) {
      $validators = $element['#upload_validators'] + $validators;
      // Keep the PHP upload limit as an upper bound.
      $webform_limit = $element['#upload_validators']['FileSizeLimit']['fileLimit'] ?? 0;
      if ($webform_limit) {
        $validators['FileSizeLimit'] = ['fileLimit' => min($webform_limit, $max_filesize)];
      }
    }

    return $validators;
  }

  /**
   * Loads the webform element plugin for the provided element.
   */
  protected function getElementPlugin(array $element) {
    /** @var \Drupal\Core\Render\ElementInfoManager $plugin_manager */
    $plugin_manager = \Drupal::service('plugin.manager.webform.element');
    $plugin_definition = $plugin_manager->getDefinition($element['#type']);

    $element_plugin = $plugin_manager->createInstance($element['#type'], $plugin_definition);

    return $element_plugin;
  }

}
