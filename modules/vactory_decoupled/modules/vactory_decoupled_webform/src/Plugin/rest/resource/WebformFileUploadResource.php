<?php

namespace Drupal\vactory_decoupled_webform\Plugin\rest\resource;

use Drupal\Component\Render\PlainTextOutput;
use Drupal\Component\Utility\Bytes;
use Drupal\Component\Utility\Environment;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockAcquiringException;
use Drupal\file\FileInterface;
use Drupal\file\Plugin\rest\resource\FileUploadResource;
use Drupal\file\Upload\ContentDispositionFilenameParser;
use Drupal\file\Upload\FileUploadResult;
use Drupal\file\Upload\InputStreamUploadedFile;
use Drupal\rest\ModifiedResourceResponse;
use Drupal\vactory_private_files_decoupled\VactoryPrivateFilesServices;
use Drupal\webform\Plugin\WebformElement\WebformManagedFileBase;
use Drupal\webform\Plugin\WebformElementManagerInterface;
use Drupal\webform\WebformInterface;
use Drupal\webform\WebformSubmissionForm;
use Drupal\webform\WebformSubmissionInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\Exception\CannotWriteFileException;
use Symfony\Component\HttpFoundation\File\Exception\NoFileException;
use Symfony\Component\HttpFoundation\File\Exception\UploadException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
   * Session key of the files an anonymous user uploaded (core upload handler).
   *
   * @see \Drupal\file\Upload\FileUploadHandler::handleFileUpload()
   */
  const ANONYMOUS_FILES_SESSION_KEY = 'anonymous_allowed_file_ids';

  /**
   * File name limit when the element sets none, as webform does.
   *
   * @see \Drupal\webform\Plugin\WebformElement\WebformManagedFileBase::prepare()
   */
  const MAX_FILENAME_LENGTH = 150;

  /**
   * The webform element plugin manager.
   *
   * @var \Drupal\webform\Plugin\WebformElementManagerInterface
   */
  protected WebformElementManagerInterface $elementManager;

  /**
   * The private files service, for the preview URL.
   *
   * @var \Drupal\vactory_private_files_decoupled\VactoryPrivateFilesServices
   */
  protected VactoryPrivateFilesServices $privateFiles;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->elementManager = $container->get('plugin.manager.webform.element');
    $instance->privateFiles = $container->get('vactory_private_files_decoupled');
    return $instance;
  }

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
    $element = $this->loadUploadElement((string) $webform_id, (string) $field_name);
    $filename = ContentDispositionFilenameParser::parseFilename($request);

    $destination = $element['#upload_location'];
    if (!$this->fileSystem->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY)) {
      throw new HttpException(500, 'Destination file path is not writable');
    }

    $validators = $this->getElementValidators($element);
    $this->checkFileNameLength($filename, $validators);

    $session_had_files = $request->hasSession() && $request->getSession()->has(static::ANONYMOUS_FILES_SESSION_KEY);
    $result = $this->handleUpload($filename, $validators, $destination);
    if (!$session_had_files && $request->hasSession()) {
      // The core handler lists the file in the session of an anonymous
      // uploader (non-public scheme), which opens a session and sets a
      // cookie. The front reads the file through the preview URL instead:
      // keep anonymous uploads without session, as before.
      $request->getSession()->remove(static::ANONYMOUS_FILES_SESSION_KEY);
    }
    if ($result->hasViolations()) {
      $errors = [];
      foreach ($result->getViolations() as $violation) {
        $errors[] = PlainTextOutput::renderFromHtml($violation->getMessage());
      }
      throw new UnprocessableEntityHttpException("Unprocessable Entity: file validation failed.\n" . implode("\n", $errors));
    }

    // The upload handler names the file after its stored name: keep the
    // name sent by the client, as the front displays it.
    $file = $result->getFile();
    $file->setFilename($filename);
    $file->save();

    // 201 Created responses return the newly created entity in the response
    // body. These responses are not cacheable, so we add no cacheability
    // metadata here.
    return new ModifiedResourceResponse($this->buildResponseData($file, $element), 201);
  }

  /**
   * Loads the file element and checks that the user may upload to it.
   *
   * Nothing is written before these checks.
   *
   * @param string $webform_id
   *   The webform ID.
   * @param string $field_name
   *   The element key.
   *
   * @return array
   *   The element, prepared for a new submission (upload location and
   *   validators).
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   *   400 for an unknown webform or element, 403 when the webform is closed
   *   or the user may not submit it or fill the element.
   */
  protected function loadUploadElement(string $webform_id, string $field_name): array {
    /** @var \Drupal\webform\WebformInterface|null $webform */
    $webform = $this->entityTypeManager->getStorage('webform')->load($webform_id);
    if (!$webform) {
      throw new BadRequestHttpException('Invalid webform_id value.');
    }
    $this->checkWebformAccess($webform);

    $element = $webform->getElement($field_name);
    if (!$element || !$this->getElementPlugin($element) instanceof WebformManagedFileBase) {
      throw new BadRequestHttpException('Invalid field_name value: not a file element.');
    }

    /** @var \Drupal\webform\WebformSubmissionInterface $webform_submission */
    $webform_submission = $this->entityTypeManager->getStorage('webform_submission')->create([
      'webform_id' => $webform->id(),
    ]);
    if (!$this->isElementAccessible($webform, $element, $webform_submission)) {
      throw new AccessDeniedHttpException('You are not allowed to upload a file to this element.');
    }

    $this->getElementPlugin($element)->prepare($element, $webform_submission);
    return $element;
  }

  /**
   * Checks that the webform is open and that the user may submit it.
   *
   * @param \Drupal\webform\WebformInterface $webform
   *   The webform.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the webform is closed or its submission is not allowed.
   */
  protected function checkWebformAccess(WebformInterface $webform): void {
    // isOpen() returns TRUE, or the message shown when the webform is closed
    // or its submission limit is reached.
    if (WebformSubmissionForm::isOpen($webform) !== TRUE) {
      throw new AccessDeniedHttpException('This webform is closed, or too many submissions have been made.');
    }
    if (!$webform->access('submission_create')) {
      throw new AccessDeniedHttpException('You are not allowed to submit this webform.');
    }
  }

  /**
   * Whether the user may fill the element, as in the webform form.
   *
   * The element and each of its parents is prepared for the submission:
   * webform then sets #access from the element #access, its access rules,
   * #private and the webform handlers.
   *
   * @param \Drupal\webform\WebformInterface $webform
   *   The webform.
   * @param array $element
   *   The element, as returned by WebformInterface::getElement().
   * @param \Drupal\webform\WebformSubmissionInterface $webform_submission
   *   The new submission.
   *
   * @return bool
   *   FALSE when the element or one of its parents is not accessible.
   */
  protected function isElementAccessible(WebformInterface $webform, array $element, WebformSubmissionInterface $webform_submission): bool {
    $accessible = TRUE;
    foreach ($element['#webform_parents'] ?? [$element['#webform_key']] as $key) {
      $item = $webform->getElement($key);
      $this->getElementPlugin($item)->prepare($item, $webform_submission);
      $accessible = $accessible && ($item['#access'] ?? TRUE) !== FALSE;
    }
    return $accessible;
  }

  /**
   * Checks the length of the file name sent by the client.
   *
   * The core upload handler replaces the FileNameLength options of the
   * element (webform's limit of 150 characters) with its own default, and
   * checks the stored name, which carries a unique prefix: the name sent by
   * the client is checked here, before anything is written.
   *
   * @param string $filename
   *   The file name sent by the client.
   * @param array $validators
   *   The file validators of the element.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When the name is longer than the limit of the element.
   */
  protected function checkFileNameLength(string $filename, array $validators): void {
    $options = $validators['FileNameLength'] ?? [];
    $max_length = (int) ($options['maxLength'] ?? static::MAX_FILENAME_LENGTH);
    if (mb_strlen($filename) <= $max_length) {
      return;
    }
    $message = $options['messageTooLong'] ?? "The file's name exceeds the %maxLength characters limit. Rename the file and try again.";
    throw new UnprocessableEntityHttpException("Unprocessable Entity: file validation failed.\n" . strtr($message, ['%maxLength' => $max_length]));
  }

  /**
   * Stores the request body through the core upload handler.
   *
   * The file is validated while still temporary (image dimensions included),
   * then moved to the destination under a unique name.
   *
   * @param string $filename
   *   The file name sent by the client.
   * @param array $validators
   *   The file validators of the element.
   * @param string $destination
   *   The upload directory of the element.
   *
   * @return \Drupal\file\Upload\FileUploadResult
   *   The upload result, with its violations.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\HttpException
   *   When the upload cannot be read, written or locked.
   */
  protected function handleUpload(string $filename, array $validators, string $destination): FileUploadResult {
    try {
      $temp_path = $this->inputStreamFileWriter->writeStreamToFile();
      $uploaded_file = new InputStreamUploadedFile(uniqid() . '-' . $filename, $filename, $temp_path, filesize($temp_path));
      return $this->fileUploadHandler->handleFileUpload($uploaded_file, $validators, $destination, FileExists::Rename, FALSE);
    }
    catch (LockAcquiringException $e) {
      throw new HttpException(503, $e->getMessage(), NULL, ['Retry-After' => 1]);
    }
    catch (UploadException | CannotWriteFileException | NoFileException $e) {
      $this->logger->error('Webform upload: the request body could not be stored in a temporary file.');
      throw new HttpException(500, 'Input file data could not be stored', $e);
    }
    catch (FileException $e) {
      throw new HttpException(500, 'Temporary file could not be moved to file location', $e);
    }
  }

  /**
   * Builds the response read by the front.
   *
   * @param \Drupal\file\FileInterface $file
   *   The saved file.
   * @param array $element
   *   The prepared webform element.
   *
   * @return array
   *   The fid, a subset of the file fields and the preview URL.
   */
  protected function buildResponseData(FileInterface $file, array $element): array {
    $file_data = [
      'fid' => [['value' => (int) $file->id()]],
      'filename' => [['value' => $file->getFilename()]],
      'filemime' => [['value' => $file->getMimeType()]],
      'filesize' => [['value' => (int) $file->getSize()]],
    ];

    $preview = '';
    if (isset($element['#file_preview'])) {
      $preview_infos = $this->privateFiles->generatePrivateFileUrl($file);
      $preview = isset($preview_infos['_default']) ? ['_default' => $preview_infos['_default']] : [];
    }

    return [
      'fid' => $file_data['fid'],
      'file' => $file_data,
      'preview' => $preview,
    ];
  }

  /**
   * Retrieves the upload validators for an element.
   *
   * Based on \Drupal\file\Plugin\Field\FieldType\FileItem as there is no
   * entity instance available here, completed with the validators prepared
   * by the webform element plugin. The type of the content is checked for
   * every upload by vactory_core.
   *
   * @param array $element
   *   The element for which to get validators.
   *
   * @return array
   *   An array of file validation constraints suitable for passing to the
   *   'file.validator' service.
   *
   * @see \Drupal\vactory_core\EventSubscriber\FileContentTypeSubscriber
   */
  protected function getElementValidators(array $element) {
    $validators = [
      // Webform's limit of the file name length, checked before the upload.
      'FileNameLength' => ['maxLength' => static::MAX_FILENAME_LENGTH],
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
    return $this->elementManager->getElementInstance($element);
  }

}
