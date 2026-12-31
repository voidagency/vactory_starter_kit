<?php

namespace Drupal\vactory_decoupled\Controller;

use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Lock\LockAcquiringException;
use Drupal\file\FileInterface;
use Drupal\file\Upload\FileUploadHandlerInterface;
use Drupal\file\Upload\FormUploadedFile;
use Drupal\locale\StringDatabaseStorage;
use Drupal\media\Entity\Media;
use Drupal\paragraphs\Entity\Paragraph;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\File\Exception\FileException as SymfonyFileException;
use Symfony\Component\HttpFoundation\File\Exception\FormSizeFileException;
use Symfony\Component\HttpFoundation\File\Exception\IniSizeFileException;
use Symfony\Component\HttpFoundation\File\Exception\NoFileException;
use Symfony\Component\HttpFoundation\File\Exception\PartialFileException;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

// phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
/**
 * Edit Live Mode Endpoint.
 *
 * Routes vactory_decoupled.edit_live_mode and
 * vactory_decoupled.edit_live_mode_image.
 *
 * @deprecated in vactory_starter_kit:3.4.2 and is removed from
 *   vactory_starter_kit:3.4.3. The "Edit live" mode is removed from the Next
 *   front (@vactorynext/core 3.4.0); its routes are removed with it.
 * @see https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md
 */
// phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
class EditLiveMode extends ControllerBase {

  use LiveModeRouteDeprecationTrait;

  /**
   * Folder of the images uploaded in live mode.
   */
  const IMAGE_DESTINATION = 'public://live-mode-images';

  /**
   * Extensions of the images accepted in live mode.
   */
  const IMAGE_EXTENSIONS = 'png gif jpg jpeg webp';

  /**
   * Largest image accepted in live mode, in bytes (10 MB).
   */
  const IMAGE_MAX_SIZE = 10485760;

  /**
   * Language manager service.
   *
   * @var \Drupal\locale\StringDatabaseStorage
   */
  protected $stringDatabaseStorage;

  /**
   * The file system service.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The file upload handler of core.
   *
   * @var \Drupal\file\Upload\FileUploadHandlerInterface
   */
  protected $fileUploadHandler;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    StringDatabaseStorage $stringDatabaseStorage,
    FileSystemInterface $file_system,
    ?FileUploadHandlerInterface $file_upload_handler = NULL,
  ) {
    $this->stringDatabaseStorage = $stringDatabaseStorage;
    $this->fileSystem = $file_system;
    if (!$file_upload_handler) {
      // phpcs:ignore Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat
      @trigger_error('Calling ' . __METHOD__ . '() without the $file_upload_handler argument is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.4.3. The class is removed with the "Edit live" mode; until then, pass the file.upload_handler service. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md', E_USER_DEPRECATED);
      $file_upload_handler = \Drupal::service('file.upload_handler');
    }
    $this->fileUploadHandler = $file_upload_handler;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('locale.storage'),
      $container->get('file_system'),
      $container->get('file.upload_handler')
    );
  }

  /**
   * Edit live mode.
   */
  public function edit(Request $request) {
    $this->deprecatedLiveModeRoute($request);
    $user_id = \Drupal::currentUser()->id();
    $user = $this->entityTypeManager()->getStorage('user')->load($user_id);
    $user_granted = $user->hasPermission('edit content live mode');

    if (!$user_granted) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => $this->t('edit content live mode permission is required'),
      ], 400);
    }
    $body = json_decode($request->getContent(), TRUE);

    if (isset($body['type']) && $body['type'] === 'i18n') {
      $result = $this->handleI18n($body);
      if (is_array($result) && isset($result['code']) && isset($result['message'])) {
        return new JsonResponse([
          'message' => $result['message'],
        ], $result['code']);
      }
    }
    elseif ($res = $this->isDfBlock($body['id'])) {
      $result = $this->handleDfBlock($res, $body);
      if (is_array($result) && isset($result['code']) && isset($result['message'])) {
        return new JsonResponse([
          'message' => $result['message'],
        ], $result['code']);
      }
    }
    elseif ($res = $this->isParagraphTitle($body['id'])) {
      $result = $this->handleParagraphTitle($res, $body);
      if (is_array($result) && isset($result['code']) && isset($result['message'])) {
        return new JsonResponse([
          'message' => $result['message'],
        ], $result['code']);
      }
    }
    else {
      $is_multiple_paragraph = isset($body['paragraphTabId']) && isset($body['templateDelta']);
      $result = NULL;
      if (!$is_multiple_paragraph) {
        $result = $this->handleParagraphComponent($body);
      }
      else {
        $result = $this->handleParagraphMultiple($body);
      }

      if (is_array($result) && isset($result['code']) && isset($result['message'])) {
        return new JsonResponse([
          'message' => $result['message'],
        ], $result['code']);
      }

      return new JsonResponse([
        'status' => TRUE,
        'message' => $this->t('Field updated !'),
      ], 200);
    }

  }

  /**
   * Edit component paragraph data.
   */
  private function handleParagraphComponent($body) {
    $result = $this->fetchParagraph($this->componentParagraphQuery($body));
    if (!$result instanceof Paragraph) {
      return $result;
    }
    $paragraph = $result;
    $component = $paragraph->get('field_vactory_component')->getValue();
    $component_data = json_decode($component[0]['widget_data'], TRUE);
    $edited = $this->editData($component_data, $body['id'], $body['content']);
    if (!$edited) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot find concerned field'),
      ];
    }
    $component_data = json_encode($component_data);
    $component[0]['widget_data'] = $component_data;
    $paragraph->field_vactory_component = $component;
    $paragraph->setNewRevision(TRUE);
    $paragraph->save();
    $last_paragraph_revision = $paragraph->getRevisionId();
    $this->handleNodeRevision($body, $body['paragraphId'], $last_paragraph_revision);
  }

  /**
   * Edit multiple paragraph data.
   */
  private function handleParagraphMultiple($body) {
    $result = $this->fetchParagraph($this->tabParagraphQuery($body));
    if (!$result instanceof Paragraph) {
      return $result;
    }
    $paragraph = $result;
    $tab = $paragraph->get('field_tab_templates')->getValue();
    // The delta comes from the request: a template that does not exist is a
    // field that cannot be found.
    $tab_data = $this->isTemplateDelta($body['templateDelta']) ? json_decode($tab[$body['templateDelta']]['widget_data'] ?? '', TRUE) : NULL;
    $edited = is_array($tab_data) && $this->editData($tab_data, $body['id'], $body['content']);
    if (!$edited) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot find concerned field'),
      ];
    }
    $tab_data = json_encode($tab_data);
    $tab[$body['templateDelta']]['widget_data'] = $tab_data;
    $paragraph->field_tab_templates = $tab;
    // Saving the tab paragraph.
    $paragraph->setNewRevision(TRUE);
    $paragraph->save();
    $last_paragraph_revision = $paragraph->getRevisionId();

    // Loading the main paragraph.
    $result = $this->fetchParagraph($this->mainParagraphQuery($body));
    if (!$result instanceof Paragraph) {
      return $result;
    }
    $main_paragraph = $result;
    $main_paragraph_tabs = $main_paragraph->get('field_vactory_paragraph_tab')->getValue();
    foreach ($main_paragraph_tabs as &$item) {
      if ($item['target_id'] == $body['paragraphTabId']) {
        $item['target_revision_id'] = $last_paragraph_revision;
        break;
      }
    }
    unset($item);

    $main_paragraph->set('field_vactory_paragraph_tab', $main_paragraph_tabs);
    $main_paragraph->setNewRevision(TRUE);
    $main_paragraph->save();
    $last_main_paragraph_revision = $main_paragraph->getRevisionId();
    $this->handleNodeRevision($body, $body['paragraphId'], $last_main_paragraph_revision);
  }

  /**
   * Query of the component paragraph of a page.
   */
  private function componentParagraphQuery(array $body) {
    return $this->paragraphQuery($body['paragraphId'], $body['nid'], 'node', 'vactory_component');
  }

  /**
   * Query of the tab paragraph of a multiple paragraph.
   */
  private function tabParagraphQuery(array $body) {
    return $this->paragraphQuery($body['paragraphTabId'], $body['paragraphId'], 'paragraph', 'vactory_paragraph_tab');
  }

  /**
   * Query of the multiple paragraph of a page.
   */
  private function mainParagraphQuery(array $body) {
    return $this->paragraphQuery($body['paragraphId'], $body['nid'], 'node', 'vactory_paragraph_multi_template');
  }

  /**
   * Query of a paragraph by id, parent and type, without access check.
   */
  private function paragraphQuery($id, $parent_id, string $parent_type, string $type) {
    return $this->entityTypeManager()->getStorage('paragraph')->getQuery()
      ->accessCheck(FALSE)
      ->condition('id', $id)
      ->condition('parent_id', $parent_id)
      ->condition('parent_type', $parent_type)
      ->condition('type', $type);
  }

  /**
   * Edit DF component.
   */
  private function editData(array &$data, string $keyString, $newValue) {
    $keys = explode('.', $keyString);
    $current = &$data;

    foreach ($keys as $key) {
      if (isset($current[$key])) {
        $current = &$current[$key];
      }
      else {
        return FALSE;
      }
    }
    $current = $newValue;
    return TRUE;
  }

  /**
   * Edit DF component.
   */
  private function fetchParagraph($paragraph_query) {
    $res = $paragraph_query->execute();
    $language_manager = $this->languageManager();
    $current_language = $language_manager->getCurrentLanguage()->getId();
    $default_language = $language_manager->getDefaultLanguage()->getId();

    if (count($res) !== 1) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot get target paragraph'),
      ];
    }
    $paragraph_id = reset($res);
    $paragraph = $this->entityTypeManager()->getStorage('paragraph')->load($paragraph_id);
    if ($current_language == $default_language) {
      return $paragraph;
    }
    elseif ($paragraph->hasTranslation($current_language)) {
      return $paragraph->getTranslation($current_language);
    }
    else {
      return [
        'code' => 400,
        'message' => $this->t('No translation founded'),
      ];
    }
  }

  /**
   * Retrieves the translation of a node for the current language.
   */
  private function getNodeTranslation($node) {
    $language_manager = $this->languageManager();
    $current_language = $language_manager->getCurrentLanguage()->getId();
    $default_language = $language_manager->getDefaultLanguage()->getId();
    if ($current_language == $default_language) {
      return $node;
    }
    elseif ($node->hasTranslation($current_language)) {
      return $node->getTranslation($current_language);
    }
    else {
      return NULL;
    }
  }

  /**
   * Handle i18n translatyion edit.
   */
  private function handleI18n($body) {
    $string = $this->stringDatabaseStorage->findString([
      'source' => $body['id'],
      'context' => '_FRONTEND',
    ]);

    if (is_null($string)) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot get key:') . ' ' . $body['id'],
      ];
    }

    $this->stringDatabaseStorage->createTranslation([
      'lid' => $string->lid,
      'language' => $this->languageManager()->getCurrentLanguage()->getId(),
      'translation' => $body['content'],
    ])->save();
    // The translations endpoint is cached by the "locale" tag (#72868).
    Cache::invalidateTags(['locale']);

    return [
      'code' => 200,
      'message' => $this->t("Translation updated"),
    ];

  }

  /**
   * Edit live mode image.
   */
  public function editImage(Request $request) {
    $this->deprecatedLiveModeRoute($request);
    $file = $request->files->get('file');
    $body = $request->request->all();
    $response = $this->checkImageRequest($file, $body);
    if (!$response) {
      $file_entity = $this->saveImage($file);
      $response = $file_entity instanceof JsonResponse ? $file_entity : $this->setImage($file, $file_entity, $body);
    }
    return $response;
  }

  /**
   * Checks an image request before anything is saved.
   *
   * @param mixed $file
   *   The uploaded file, if any.
   * @param array $body
   *   The request parameters.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   The error response, or NULL if the image can be saved.
   */
  private function checkImageRequest($file, array $body): ?JsonResponse {
    $response = NULL;
    $user_id = \Drupal::currentUser()->id();
    $user = $this->entityTypeManager()->getStorage('user')->load($user_id);
    if (!$user->hasPermission('edit content live mode')) {
      $response = new JsonResponse([
        'status' => FALSE,
        'message' => $this->t('edit content live mode permission is required'),
      ], 400);
    }
    elseif (!$file instanceof UploadedFile) {
      $response = new JsonResponse([
        'error' => 'No file uploaded',
      ], Response::HTTP_BAD_REQUEST);
    }
    // The target is checked before the file and the media are created.
    elseif ($error = $this->checkImageTarget($body)) {
      $response = new JsonResponse([
        'message' => $error['message'],
      ], $error['code']);
    }
    return $response;
  }

  /**
   * Creates the media of a saved image and sets it on the target.
   *
   * @param \Symfony\Component\HttpFoundation\File\UploadedFile $file
   *   The uploaded file.
   * @param \Drupal\file\FileInterface $file_entity
   *   The saved file.
   * @param array $body
   *   The request parameters.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response.
   */
  private function setImage(UploadedFile $file, FileInterface $file_entity, array $body): JsonResponse {
    // Create the media entity.
    $media = Media::create([
      'bundle' => 'image',
      'name' => $file->getClientOriginalName(),
      'status' => 1,
      'field_media_image' => [
        'target_id' => $file_entity->id(),
        'alt' => $file->getClientOriginalName(),
        'title' => $file->getClientOriginalName(),
      ],
    ]);
    $media->save();

    $body['content'] = [
      uniqid() => [
        'selection' => [
          [
            'target_id' => $media->id(),
          ],
        ],
      ],
    ];
    if ($res = $this->isDfBlock($body['id'])) {
      $result = $this->handleDfBlock($res, $body);
    }
    elseif (!isset($body['paragraphTabId']) || !isset($body['templateDelta'])) {
      $result = $this->handleParagraphComponent($body);
    }
    else {
      $result = $this->handleParagraphMultiple($body);
    }

    if (is_array($result) && isset($result['code']) && isset($result['message'])) {
      $response = new JsonResponse([
        'message' => $result['message'],
      ], $result['code']);
    }
    else {
      $response = new JsonResponse([
        'status' => TRUE,
        'message' => $this->t('Image updated !'),
      ], 200);
    }
    return $response;
  }

  /**
   * Checks the target of an image before anything is saved.
   *
   * @param array $body
   *   The request parameters: id, and for a paragraph nid, paragraphId,
   *   and for a multiple paragraph paragraphTabId and templateDelta.
   *
   * @return array|null
   *   An error ('code' and 'message'), or NULL if the field to edit exists.
   */
  private function checkImageTarget(array $body): ?array {
    $id = $body['id'] ?? NULL;
    if (!is_string($id) || $id === '') {
      return $this->targetError($this->t('Missing target id'));
    }
    if ($res = $this->isDfBlock($id)) {
      return $this->checkBlockTarget($res);
    }
    return $this->checkParagraphTarget($body, $id);
  }

  /**
   * Checks the block and the field targeted by an image.
   *
   * @return array|null
   *   An error ('code', 'message'), or NULL if the field exists.
   */
  private function checkBlockTarget(array $res): ?array {
    $block = $this->loadDfBlock($res['block_id']);
    if (!$block) {
      return $this->targetError($this->t('Cannot find target block !'));
    }
    $widget_data = $block->get('field_dynamic_block_components')->getValue()[0]['widget_data'] ?? NULL;
    return $this->checkWidgetField($widget_data, $res['id']);
  }

  /**
   * Checks the paragraph and the field targeted by an image.
   *
   * @return array|null
   *   An error ('code', 'message'), or NULL if the field exists.
   */
  private function checkParagraphTarget(array $body, string $id): ?array {
    if (!is_scalar($body['nid'] ?? NULL) || !is_scalar($body['paragraphId'] ?? NULL)) {
      return $this->targetError($this->t('Cannot get target paragraph'));
    }
    if (!$this->isValidTabTarget($body)) {
      return $this->targetError($this->t('Invalid template delta'));
    }
    $widget_data = $this->paragraphWidgetData($body);
    return is_array($widget_data) ? $widget_data : $this->checkWidgetField($widget_data, $id);
  }

  /**
   * Whether the tab and template of a multiple paragraph are well formed.
   *
   * Without paragraphTabId and templateDelta, the target is a component
   * paragraph. Otherwise paragraphTabId is a single value and templateDelta
   * an integer zero or greater; its bounds are checked on the tab.
   */
  private function isValidTabTarget(array $body): bool {
    if (!isset($body['paragraphTabId']) || !isset($body['templateDelta'])) {
      return TRUE;
    }
    return is_scalar($body['paragraphTabId']) && $this->isTemplateDelta($body['templateDelta']);
  }

  /**
   * Whether a value is a template delta: an integer zero or greater.
   */
  private function isTemplateDelta($delta): bool {
    return is_int($delta) ? $delta >= 0 : is_string($delta) && preg_match('/^(0|[1-9]\d*)$/D', $delta) === 1;
  }

  /**
   * An error of the target of an image: code 400 and the message.
   */
  private function targetError($message): array {
    return [
      'code' => 400,
      'message' => $message,
    ];
  }

  /**
   * Dynamic field data of the target paragraph of an image.
   *
   * @return string|array|null
   *   The JSON data of the dynamic field, or an error ('code', 'message').
   */
  private function paragraphWidgetData(array $body): string|array|null {
    if (!isset($body['paragraphTabId']) || !isset($body['templateDelta'])) {
      $paragraph = $this->fetchParagraph($this->componentParagraphQuery($body));
      $field = 'field_vactory_component';
      $delta = 0;
    }
    else {
      $main = $this->fetchParagraph($this->mainParagraphQuery($body));
      $paragraph = $main instanceof Paragraph ? $this->fetchParagraph($this->tabParagraphQuery($body)) : $main;
      $field = 'field_tab_templates';
      $delta = (int) $body['templateDelta'];
    }
    if (!$paragraph instanceof Paragraph) {
      return $paragraph;
    }
    $values = $paragraph->get($field)->getValue();
    // A template delta must be one of the templates of the tab.
    $in_bounds = $field !== 'field_tab_templates' || isset($values[$delta]);
    return $in_bounds ? ($values[$delta]['widget_data'] ?? NULL) : $this->targetError($this->t('Invalid template delta'));
  }

  /**
   * Checks that a key path exists in the data of a dynamic field.
   *
   * @return array|null
   *   An error ('code', 'message'), or NULL if the field exists.
   */
  private function checkWidgetField(?string $widget_data, string $key): ?array {
    $data = json_decode($widget_data ?? '', TRUE);
    if (!is_array($data) || !$this->editData($data, $key, NULL)) {
      return $this->targetError($this->t('Cannot find concerned field'));
    }
    return NULL;
  }

  /**
   * Saves an uploaded image with the file upload handler of core.
   *
   * The file must be a png, gif, jpg, jpeg or webp image of at most 10 MB.
   * Its name is sanitized by core, renamed if a file has the same name, and
   * the file belongs to the current user.
   *
   * @param \Symfony\Component\HttpFoundation\File\UploadedFile $file
   *   The uploaded file.
   *
   * @return \Drupal\file\FileInterface|\Symfony\Component\HttpFoundation\JsonResponse
   *   The permanent file, or the error response.
   */
  protected function saveImage(UploadedFile $file): FileInterface|JsonResponse {
    $destination = self::IMAGE_DESTINATION;
    $this->fileSystem->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $validators = [
      'FileExtension' => ['extensions' => self::IMAGE_EXTENSIONS],
      'FileIsImage' => [],
      'FileSizeLimit' => ['fileLimit' => self::IMAGE_MAX_SIZE],
    ];
    try {
      // Drupal 10: without $throw = FALSE, an upload error throws; Drupal 11
      // has no such argument and returns the violations.
      $result = $this->fileUploadHandler->handleFileUpload(new FormUploadedFile($file), $validators, $destination, FileExists::Rename, FALSE);
    }
    catch (FileException | SymfonyFileException | LockAcquiringException $e) {
      return $this->uploadErrorResponse($e);
    }
    if ($result->hasViolations()) {
      $messages = [];
      foreach ($result->getViolations() as $violation) {
        $messages[] = strip_tags((string) $violation->getMessage());
      }
      return new JsonResponse([
        'error' => implode(' ', $messages),
      ], Response::HTTP_BAD_REQUEST);
    }
    $file_entity = $result->getFile();
    $file_entity->setPermanent();
    $file_entity->save();
    return $file_entity;
  }

  /**
   * Response to an exception of the file upload handler.
   *
   * An upload refused by PHP (file larger than its limits, partial upload,
   * no file) is an error of the request: 400 with its message. Any other
   * exception (file not written, lock not acquired) is an error of the
   * server: 500, logged.
   *
   * @param \Exception $e
   *   The exception.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The error response.
   */
  private function uploadErrorResponse(\Exception $e): JsonResponse {
    $refused_upload = $e instanceof IniSizeFileException || $e instanceof FormSizeFileException || $e instanceof PartialFileException || $e instanceof NoFileException;
    if (!$refused_upload) {
      $this->getLogger('vactory_decoupled')->error('Live mode image upload: @message', ['@message' => $e->getMessage()]);
    }
    return new JsonResponse([
      'error' => $refused_upload ? $e->getMessage() : 'The file could not be saved.',
    ], $refused_upload ? Response::HTTP_BAD_REQUEST : Response::HTTP_INTERNAL_SERVER_ERROR);
  }

  /**
   * Validates the given ID and extracts the block ID and the ID if valid.
   *
   * The function checks if the input string is in the format "block:id|value",
   * where:
   * - "block:id" must be in the format `block:number` (e.g., `block:123`).
   * - The second part after the `|` can be any string.
   *
   * If the format is valid, the function returns an array containing:
   * - 'block_id': The extracted numeric ID from "block:id".
   * - 'id': The second part of the string after the `|`.
   *
   * Otherwise, it returns `FALSE`.
   *
   * @param string $id
   *   The ID string to validate and extract from.
   *
   * @return mixed
   *   An array with 'block_id' and 'id' if valid,
   *   or `FALSE` if the format is invalid.
   */
  private function isDfBlock(string $id) {
    // Check if the ID contains two parts separated by "|".
    $parts = explode('|', $id);

    // Ensure there are exactly two parts.
    if (count($parts) !== 2) {
      return FALSE;
    }

    // Check if the first part is in the format block:id.
    if (preg_match('/^block:(\d+)$/', $parts[0], $matches)) {
      // Extract the id from the first part.
      return [
        'block_id' => $matches[1],
        'id' => $parts[1],
      ];
    }

    return FALSE;
  }

  /**
   * Handles the dynamic block update by processing the provided data.
   *
   * The function loads the block content specified by `block_id`, retrieves its
   * components, and updates the relevant part based on the provided data.
   * It returns error if the block is not found or the target field is missing.
   *
   * @param array $res
   *   An array containing the 'block_id' and the specific 'id' to be edited.
   * @param array $body
   *   An array containing the data to be used for updating the block.
   *
   * @return array
   *   An associative array with a status 'code' and a 'message'.
   *   - 'code' => 200 if the update was successful, 400 otherwise.
   *   - 'message' => A message indicating the result of the operation.
   *
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  private function handleDfBlock(array $res, array $body) {
    $block = $this->loadDfBlock($res['block_id']);
    if (!$block) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot find target block !'),
      ];
    }

    $component = $block->get('field_dynamic_block_components')->getValue();
    $component_data = json_decode($component[0]['widget_data'], TRUE);
    $edited = $this->editData($component_data, $res['id'], $body['content']);
    if (!$edited) {
      return [
        'code' => 400,
        'message' => $this->t('Cannot find concerned field'),
      ];
    }

    $component_data = json_encode($component_data);
    $component[0]['widget_data'] = $component_data;
    $block->field_dynamic_block_components = $component;
    $block->setNewRevision(TRUE);
    $block->revision_log = 'Update from live mode : ' . json_encode($body);
    $block->setRevisionCreationTime(time());
    $block->setRevisionUserId(\Drupal::currentUser()->id());
    $block->set('revision_translation_affected', TRUE);
    $block->save();

    return [
      'code' => 200,
      'message' => $this->t('Block updated !'),
    ];
  }

  /**
   * Loads a block of the live mode, in the current language if translated.
   *
   * @return \Drupal\block_content\Entity\BlockContent|null
   *   The block, or NULL if it does not exist.
   */
  private function loadDfBlock($block_id): ?BlockContent {
    $block = BlockContent::load($block_id);
    if (!$block) {
      return NULL;
    }
    $language_manager = $this->languageManager();
    $current_language = $language_manager->getCurrentLanguage()->getId();
    $default_language = $language_manager->getDefaultLanguage()->getId();
    if ($current_language !== $default_language && $block->hasTranslation($current_language)) {
      $block = $block->getTranslation($current_language);
    }
    return $block;
  }

  /**
   * Validates the given ID string and extracts the numeric ID if valid.
   *
   * The function checks if the input string matches the format
   * "paragraph_title|{$id}", where "{$id}" is a numeric identifier.
   *
   * If the format is valid, the function returns the extracted numeric ID.
   * Otherwise, it returns `false`.
   *
   * @param string $id
   *   The ID string to validate and extract from.
   *
   * @return mixed
   *   The extracted numeric ID if valid, or `false` if the format is invalid.
   */
  private function isParagraphTitle(string $id) {
    // Check if the ID matches the required format.
    if (preg_match('/^paragraph_title\|(\d+)$/', $id, $matches)) {
      // Return the extracted ID.
      return $matches[1];
    }

    // Return false if the format is invalid.
    return FALSE;
  }

  /**
   * Handles the update of a paragraph's title.
   *
   * This function updates the title of a paragraph associated with a specific
   * node. It retrieves the paragraph, sets a new title, creates a new revision,
   * and saves the changes. After updating the paragraph, it also handles the
   * node revision associated with the updated paragraph.
   *
   * @param int $res
   *   The ID of the paragraph to update.
   * @param array $body
   *   An associative array containing the node ID ('nid') and
   *   the new content ('content') for the paragraph title.
   *
   * @return array
   *   An associative array with a status code
   *   and message indicating the result of the operation.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   * @throws \Drupal\Core\Entity\EntityStorageException
   */
  private function handleParagraphTitle($res, array $body) {
    $paragraph_query = $this->entityTypeManager()->getStorage('paragraph')->getQuery();
    $paragraph_query
      ->accessCheck(FALSE)
      ->condition('id', $res)
      ->condition('parent_id', $body['nid'])
      ->condition('parent_type', 'node')
      ->condition('type', 'vactory_component');

    $result = $this->fetchParagraph($paragraph_query);
    if (!$result instanceof Paragraph) {
      return $result;
    }
    $paragraph = $result;
    $paragraph->set('field_vactory_title', $body['content']);
    $paragraph->setNewRevision(TRUE);
    $paragraph->save();

    $last_paragraph_revision = $paragraph->getRevisionId();
    $this->handleNodeRevision($body, $res, $last_paragraph_revision);

    return [
      'code' => 200,
      'message' => $this->t('Paragraph title updated !'),
    ];

  }

  /**
   * Handles the creation of a new node revision after a paragraph update.
   *
   * This function updates the node's paragraph field to point to the new
   * revision of the updated paragraph. It then creates and saves a new revision
   * of the node.
   *
   * @param array $body
   *   An associative array containing the node ID
   *   ('nid') and additional data for the node.
   * @param int $paragraphId
   *   The ID of the paragraph that was updated.
   * @param int $lastParagraphRevision
   *   The ID of the latest paragraph revision.
   *
   * @return array|void
   *   An associative array with a 'status' and 'message' indicating
   *   the result of the operation. 'status' is 400 if the node is
   *   not found or has no translation; otherwise, it returns void.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  private function handleNodeRevision(array $body, $paragraphId, $lastParagraphRevision) {
    $node = $this->entityTypeManager()->getStorage('node')->load($body['nid']);
    $node = $this->getNodeTranslation($node);

    if (is_null($node)) {
      return [
        'status' => 400,
        'message' => $this->t('No translation founded for this page'),
      ];
    }

    $node_paragraphs = $node->get('field_vactory_paragraphs')->getValue();
    foreach ($node_paragraphs as &$item) {
      if ($item['target_id'] == $paragraphId) {
        $item['target_revision_id'] = $lastParagraphRevision;
        break;
      }
    }
    unset($item);
    $node->set('field_vactory_paragraphs', $node_paragraphs);

    $node->setNewRevision(TRUE);
    $node->revision_log = 'Update from live mode : ' . json_encode($body);
    $node->setRevisionCreationTime(time());
    $node->setRevisionUserId(\Drupal::currentUser()->id());
    $node->set('revision_translation_affected', TRUE);
    $node->save();
  }

}
