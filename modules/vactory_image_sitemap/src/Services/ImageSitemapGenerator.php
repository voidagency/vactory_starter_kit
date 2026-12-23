<?php

namespace Drupal\vactory_image_sitemap\Services;

use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Language\LanguageInterface;
use Drupal\Core\Url;

/**
 * Generates the image XML sitemap of each language in a batch.
 *
 * @package Drupal\vactory_image_sitemap\Services
 */
class ImageSitemapGenerator {

  /**
   * Directory of the generated files, read by the sitemap controller.
   */
  public const DIRECTORY = 'public://image_sitemap';

  /**
   * Generate image sitemap process.
   */
  public function process() {
    $used_images = static::usedImages();
    if (empty($used_images)) {
      return;
    }
    $content_types = \Drupal::entityTypeManager()->getStorage('node_type')
      ->loadMultiple();
    if (!$content_types) {
      return;
    }
    $image_fields = static::imageFields(array_keys($content_types));
    $operations = [];
    // Prepare batch operations.
    foreach (\Drupal::languageManager()->getLanguages() as $language) {
      $operations[] = [
        static::class . '::imageSitemapNormalizerBatchProcess',
        [
          $language,
          $image_fields,
          $used_images,
        ],
      ];
    }
    if (empty($operations)) {
      return;
    }
    $operations[] = [
      static::class . '::imageSitemapGenerateBatchProcess',
      [],
    ];
    $batch = [
      'title' => 'Generate Image XML Sitemap...',
      'operations' => $operations,
      'finished' => static::class . '::imageSitemapGenerateBatchFinish',
    ];
    // Process batch.
    batch_set($batch);
    if (php_sapi_name() === 'cli') {
      // Running from drush context case.
      drush_backend_batch_process();
    }
  }

  /**
   * Public images that are used somewhere (file usage).
   */
  protected static function usedImages(): array {
    $query = \Drupal::service('database')->select('file_managed', 'fm');
    $query->join('file_usage', 'fu', 'fu.fid = fm.fid');
    $query->fields('fm', ['fid', 'filename', 'uri']);
    $query->fields('fu', ['id']);
    $query->condition('fm.filemime', 'image%', 'LIKE');
    $query->condition('fm.uri', 'private://%', 'NOT LIKE');
    return $query->execute()->fetchAll();
  }

  /**
   * Media image fields of the node types not excluded in the settings.
   *
   * @param string[] $content_types
   *   Node type ids.
   *
   * @return array
   *   One entry per field: field name and whether it is translatable.
   */
  protected static function imageFields(array $content_types): array {
    $image_fields = [];
    $excluded_content_types = \Drupal::config('vactory_image_sitemap.settings')->get('excluded_content_types');
    foreach ($content_types as $type) {
      if (in_array($type, $excluded_content_types, TRUE)) {
        continue;
      }
      $field_definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $type);
      foreach ($field_definitions as $field_name => $field_definition) {
        if (static::isMediaImageField($field_definition)) {
          $image_fields[] = [
            'field_name' => $field_name,
            'translatable' => $field_definition->isTranslatable(),
          ];
        }
      }
    }
    return $image_fields;
  }

  /**
   * Whether a field references media and accepts the image media type.
   *
   * A NULL list of target bundles means every media type, image included
   * (core DefaultSelection).
   */
  protected static function isMediaImageField(FieldDefinitionInterface $field_definition): bool {
    if ($field_definition->getType() !== 'entity_reference') {
      return FALSE;
    }
    $settings = $field_definition->getSettings();
    if (($settings['handler'] ?? NULL) !== 'default:media') {
      return FALSE;
    }
    $target_bundles = $settings['handler_settings']['target_bundles'] ?? NULL;
    return $target_bundles === NULL || in_array('image', (array) $target_bundles, TRUE);
  }

  /**
   * Normalize existing media image operation process.
   */
  public static function imageSitemapNormalizerBatchProcess(
    LanguageInterface $language,
    $image_fields,
    $used_images,
    &$context,
  ) {
    $langcode = $language->getId();
    $image_sitemap = $context['results']['image_sitemap'] ?? [];
    // Each language has a sitemap file, even without image.
    $image_sitemap[$langcode] = $image_sitemap[$langcode] ?? [];
    foreach ($image_fields as $image_field_info) {
      $nids = static::nodeIdsWithField($image_field_info, $langcode);
      $nodes = \Drupal::entityTypeManager()->getStorage('node')
        ->loadMultiple($nids);
      foreach ($nodes as $nid => $node) {
        if ($node->hasTranslation($langcode)) {
          $node = $node->getTranslation($langcode);
        }
        $images = static::nodeImages($node->get($image_field_info['field_name'])->getValue(), $used_images);
        if (!$images) {
          continue;
        }
        $image_sitemap[$langcode][$nid]['node'] = Url::fromRoute('entity.node.canonical', ['node' => $node->id()], [
          'language' => $language,
          'absolute' => TRUE,
        ])->toString();
        foreach ($images as $image) {
          $image_sitemap[$langcode][$nid]['images'][] = $image;
        }
      }
    }
    $context['results']['image_sitemap'] = $image_sitemap;
    $context['message'] = t('Fetch and normalize existing used media image...');
  }

  /**
   * Ids of the nodes that have a value in the image field, in a language.
   *
   * @param array $image_field_info
   *   Field name and whether the field is translatable.
   * @param string $langcode
   *   Language of the sitemap.
   *
   * @return array
   *   Node ids.
   */
  protected static function nodeIdsWithField(array $image_field_info, string $langcode): array {
    $query = \Drupal::service('database')->select('node__' . $image_field_info['field_name'], 'nit');
    $query->fields('nit', ['entity_id']);
    $query->condition('nit.langcode', $langcode);
    if (!$image_field_info['translatable']) {
      // The images of a field that is not translatable are the same in every
      // translation: list them once, in the sitemap of the original language
      // of the node.
      $query->join('node_field_data', 'nfd', 'nfd.nid = nit.entity_id AND nfd.langcode = nit.langcode');
      $query->condition('nfd.default_langcode', 1);
    }
    $query->distinct();
    return array_map(function ($object) {
      return $object->entity_id;
    }, $query->execute()->fetchAll());
  }

  /**
   * Sitemap entries of the used images referenced by a field value.
   *
   * @param array $field_values
   *   Values of the media field of the node.
   * @param array $used_images
   *   Used images (file and usage id), in their order.
   *
   * @return array
   *   One entry per referenced image: location and title.
   */
  protected static function nodeImages(array $field_values, array $used_images): array {
    $node_image_ids = array_map(function ($value) {
      return $value['target_id'];
    }, $field_values);
    $file_url_generator = \Drupal::service('file_url_generator');
    $images = [];
    foreach ($used_images as $used_image) {
      if (in_array($used_image->id, $node_image_ids)) {
        $images[] = [
          'image_loc' => $file_url_generator->generateAbsoluteString($used_image->uri),
          'image_title' => $used_image->filename,
        ];
      }
    }
    return $images;
  }

  /**
   * Generate image sitemap xml file operation process.
   */
  public static function imageSitemapGenerateBatchProcess(&$context) {
    $image_sitemap = $context['results']['image_sitemap'] ?? [];
    foreach ($image_sitemap as $langcode => $sitemap_infos) {
      $total_urls = 0;
      $output = '<?xml version="1.0" encoding="UTF-8"?>';
      $output .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"
          xmlns:image="http://www.google.com/schemas/sitemap-image/1.1">';
      foreach ($sitemap_infos as $sitemap_info) {
        $output .= '<url><loc>' . $sitemap_info['node'] . '</loc>';
        foreach ($sitemap_info['images'] as $image) {
          $output .= '<image:image><image:loc>' . $image['image_loc'] . '</image:loc><image:title>' . $image['image_title'] . '</image:title></image:image>';
          $total_urls++;
        }
        $output .= '</url>';
      }
      $output .= '</urlset>';
      // Read by the controller from public://image_sitemap.
      $path = self::DIRECTORY;
      \Drupal::service('file_system')->prepareDirectory($path, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $time = time();
      $filename = $langcode . '_image_sitemap.xml';
      if (\Drupal::service('file_system')->saveData($output, $path . '/' . $filename, FileExists::Replace)) {
        \Drupal::configFactory()->getEditable('vactory_image_sitemap.settings')
          ->set('created', $time)
          ->set($langcode . '_number_of_urls', $total_urls)
          ->save();
      }
    }
    $context['message'] = t('Generate final media xml sitemap file for each enabled language...');
  }

  /**
   * Image sitemap batch finished callback.
   */
  public static function imageSitemapGenerateBatchFinish($success, $results, $operations) {
    if ($success) {
      $message = t('Image sitemap has been successfully generated!');
      \Drupal::messenger()->addStatus($message);
    }
    else {
      $message = t('Finished with an error.');
      \Drupal::messenger()->addError($message);
    }
  }

}
