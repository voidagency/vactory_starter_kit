<?php

namespace Drupal\vactory_dynamic_field_dummy\Services;

use Drupal\Component\Utility\Random;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\StreamWrapperInterface;
use Drupal\Core\StreamWrapper\StreamWrapperManager;
use Drupal\file\Entity\File;
use Drupal\file_entity\Entity\FileEntity;
use Drupal\media\Entity\Media;
use Drupal\paragraphs\Entity\Paragraph;

/**
 * Generate dummy content service.
 */
class GenerateDummyPageService {

  /**
   * Prepare content.
   */
  public static function prepareContent(array $settings): array {
    $multiple = $settings['multiple'] ?? FALSE;
    $limit = $multiple ? ($settings['limit'] ?? 3) : 1;
    $examples = $settings['examples'] ?? [];
    $fieldsContent = [
      'extra_field' => static::prepareExtraFields($settings['extra_fields'] ?? [], $examples['extra_fields'] ?? []),
      'pending_content' => [],
    ];
    // Prepare main content.
    for ($i = 0; $i < $limit; $i++) {
      array_push($fieldsContent, static::prepareItem($settings['fields'] ?? [], $examples['fields'][$i] ?? []));
    }
    return $fieldsContent;
  }

  /**
   * Prepare one item of the main content; a field without example is random.
   */
  private static function prepareItem(array $fields, array $example): array {
    $item = [];
    foreach ($fields as $key => $field) {
      if (strpos($key, 'group_') === 0) {
        unset($field['g_title']);
        foreach ($field as $field_key => $value) {
          $item[$key][$field_key] = static::prepareContentForField($value, $example[$key][$field_key] ?? NULL);
        }
      }
      else {
        $item[$key] = static::prepareContentForField($field, $example[$key] ?? NULL);
      }
    }
    return $item;
  }

  /**
   * Prepare extra fields.
   */
  private static function prepareExtraFields(array $extraFields, array $examples): array {
    $content = [];
    foreach ($extraFields as $key => $extraField) {
      if (strpos($key, 'group_') === 0) {
        unset($extraField['g_title']);
        foreach ($extraField as $field_key => $value) {
          $content[$key][$field_key] = static::prepareContentForField($value);
        }
      }
      else {
        $content[$key] = $examples[$key] ?? static::prepareContentForField($extraField);
      }
    }
    return $content;
  }

  /**
   * Prepare content for field.
   */
  private static function prepareContentForField($field, $example = "") {
    $item = NULL;
    $random = new Random();
    switch ($field['type'] ?? "") {
      case 'text':
        $item = $example ?? $random->sentences(4);
        break;

      case 'textarea':
        $item = $example ?? $random->sentences(14);
        break;

      case 'text_format':
        $item = [
          "value" => $example ?? "<p>{$random->paragraphs(5)}</p>",
          "format" => "basic_html",
        ];
        break;

      case 'url_extended':
        $link_title = $random->word(12);
        $link_url = 'https://void.fr';
        if ($example) {
          $result = static::extractLabelAndUrl($example);
          if ($result) {
            $link_title = $result['label'];
            $link_url = $result['url'];
          }
        }
        $item = [
          'title' => $link_title,
          'url' => $link_url,
          'attributes' => [
            'target' => '_self',
            'rel' => '',
            'class' => '',
            'id' => "link-{$random->machineName(14)}",
          ],
        ];
        break;

      case 'image':
        $item = self::prepareImageField($random, $example);
        break;

      case 'file':
        $item = self::prepareFileField($random, $example);
        break;

      case 'remote_video':
        $item = self::prepareRemoteVideoField($random, $example);
        break;

      case 'checkbox':
        $item = $example ?? 1;
        break;

      case 'vactory_icon_picker':
        $item = $example ?? 'arrow-circle-left-solid';
        break;

      case 'json_api_collection':
      case 'json_api_cross_bundles':
      case 'node_queue':
        $item = $field['options']['#default_value'];
        break;

      case 'webform_decoupled':
        $item = [
          'id' => $field['options']['#default_value']['webform_id'] ?? 'contact',
          'style' => '',
          'buttons' => '',
        ];
        break;
    }
    return $item;
  }

  /**
   * Extract label and url.
   */
  private static function extractLabelAndUrl($input) {
    if (preg_match('/^(.*?)\s*\(([^\)]+)\)$/', $input, $matches)) {
      return [
        'label' => trim($matches[1]),
        'url' => trim($matches[2]),
      ];
    }
    return NULL;
  }

  /**
   * Prepare image field.
   */
  private static function prepareImageField($random, $example) {
    try {
      $source = static::imageSource($example);
      if ($source === NULL) {
        // phpcs:ignore -- Back-office message, not a front string.
        \Drupal::messenger()->addError(t('No dummy image in the assets/images folder of vactory_dynamic_field_dummy.'));
        return NULL;
      }
      $filePath = 'public://generated-media-for-dummy-content-' . basename($source);
      $image_data = file_get_contents($source);
      $file_repository = \Drupal::service('file.repository');
      $image = $file_repository->writeData($image_data, $filePath, FileSystemInterface::EXISTS_REPLACE);
      $image_file = File::load($image->id());
      $image_info = getimagesize($image_file->getFileUri());
      $image_file->save();

      $image_media = Media::create([
        'name' => 'Generated Media for dummy content',
        'bundle' => 'image',
        'uid' => \Drupal::currentUser()->id(),
        'field_media_image' => [
          'target_id' => $image_file->id(),
          // phpcs:ignore -- Back-office content, not a front string.
          'alt' => t('Generated Media for dummy content'),
          // phpcs:ignore -- Back-office content, not a front string.
          'title' => t('Generated Media for dummy content'),
          'width' => $image_info[0] ?? 200,
          'height' => $image_info[1] ?? 200,
        ],

      ]);
      $image_media->setPublished()->save();
      return [
        $random->machineName(32) => [
          "selection" => [
            [
              "remove_button" => "Remove",
              "target_id" => $image_media->id(),
              "weight" => 0,
            ],
          ],
          "open_button" => "Add media",
          "media_library_selection" => "",
          "media_library_update_widget" => "Update widget",
        ],
      ];
    }
    catch (\Exception $e) {
      \Drupal::messenger()->addError($e->getMessage());
      return NULL;
    }
  }

  /**
   * Local file of a dummy image: the example, or an image of the module.
   *
   * No image is downloaded (Redmine #72981): a remote example is replaced by
   * an image shipped by the module. NULL: the module ships no image.
   */
  private static function imageSource($example): ?string {
    if (is_string($example) && $example !== '') {
      if (static::isLocalPath($example) && is_readable($example)) {
        return $example;
      }
      \Drupal::logger('vactory_dynamic_field_dummy')->warning('Example image @example is not a readable local file: an image shipped by the module is used instead.', ['@example' => $example]);
    }
    $images = glob(dirname(__DIR__, 2) . '/assets/images/*.jpg') ?: [];
    return $images ? $images[array_rand($images)] : NULL;
  }

  /**
   * Whether a path is local: no scheme, or a local Drupal stream wrapper.
   *
   * Allow list: every other scheme (http, ftp, data, phar…) is refused.
   */
  private static function isLocalPath(string $path): bool {
    $scheme = StreamWrapperManager::getScheme($path);
    if ($scheme === FALSE) {
      return TRUE;
    }
    $local = \Drupal::service('stream_wrapper_manager')->getWrappers(StreamWrapperInterface::LOCAL);
    return isset($local[$scheme]);
  }

  /**
   * Prepare file field.
   */
  private static function prepareFileField($random, $example) {
    $extension_list = \Drupal::service('extension.list.module');
    $filepath = !empty($example) ? $example : $extension_list->getPath('vactory_dynamic_field_dummy') . '/assets/pdf-test.pdf';
    $file_media = NULL;
    if (!file_exists("public://" . basename($filepath))) {
      $directory = 'public://';
      $file_system = \Drupal::service('file_system');
      $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $file_system->copy($filepath, $directory . '/' . basename($filepath), FileSystemInterface::EXISTS_REPLACE);
      $file = File::create([
        'filename' => basename($filepath),
        'uri' => 'public://' . basename($filepath),
        'status' => 1,
        'uid' => \Drupal::currentUser()->id(),
      ]);
      $file->isNew();
      $file->save();
      $file_media = Media::create([
        'name' => 'Generated Media File for dummy content',
        'bundle' => 'file',
        'uid' => \Drupal::currentUser()->id(),
        'status' => 0,
        'field_media_file' => [
          'target_id' => $file->id(),
        ],
      ]);
      $file_media->setPublished()->save();
    }
    else {
      $files = \Drupal::entityTypeManager()
        ->getStorage('file')
        ->loadByProperties(['uri' => 'public://' . basename($filepath)]);
      $file = reset($files) ?: NULL;
      $file_media = Media::create([
        'name' => 'Generated Media File for dummy content',
        'bundle' => 'file',
        'uid' => \Drupal::currentUser()->id(),
        'status' => 0,
        'field_media_file' => [
          'target_id' => $file->id(),
        ],
      ]);
      $file_media->setPublished()->save();
    }
    if ($file instanceof FileEntity) {
      return [
        $random->machineName(32) => [
          "selection" => [
            [
              "remove_button" => "Remove",
              "target_id" => $file_media->id(),
              "weight" => 0,
            ],
          ],
          "open_button" => "Add media",
          "media_library_selection" => "",
          "media_library_update_widget" => "Update widget",
        ],
      ];
    }
    return NULL;
  }

  /**
   * Prepare remote video field.
   */
  private static function prepareRemoteVideoField($random, $example) {
    try {
      $video_media = Media::create([
        'bundle' => 'remote_video',
        'uid' => 1,
        'name' => 'Remote video',
        'field_media_oembed_video' => [
          'value' => !empty($example) ? $example : 'https://www.youtube.com/watch?v=XrM-ZneIUPw',
        ],
      ]);
      $video_media->save();
      return [
        $random->machineName(32) => [
          "selection" => [
            [
              "remove_button" => "Remove",
              "target_id" => $video_media->id(),
              "weight" => 0,
            ],
          ],
          "open_button" => "Add media",
          "media_library_selection" => "",
          "media_library_update_widget" => "Update widget",
        ],
      ];
    }
    catch (\Exception $e) {
      \Drupal::messenger()->addError($e->getMessage());
      return NULL;
    }
  }

  /**
   * Create paragraph.
   */
  public static function createParagraph($widget_id, $widget_data) {
    $paragraph = [
      "type" => "vactory_component",
      "field_vactory_title" => "Generated Template For : {$widget_id}",
      "field_vactory_component" => [
        "widget_id" => $widget_id,
        "widget_data" => json_encode($widget_data),
      ],
    ];

    $paragraph = Paragraph::create($paragraph);
    $paragraph->save();
    return $paragraph;
  }

  /**
   * Matches pattern string:string.
   */
  public static function matchesPattern($string) {
    $pattern = '/^([\w\-]+):([\w\-]+)$/';

    if (preg_match($pattern, $string, $matches)) {
      return TRUE;
    }
    else {
      return FALSE;
    }
  }

}
