<?php

/**
 * @file
 * Site state of the Dynamic Field parcours of Redmine #73160.
 *
 * Run by `drush php:script dynamic-field-extra.php -- <setup|restore> <case>`.
 * `setup` keeps what `restore` needs in the state
 * (e2e_dynamic_field_extra.<case>), then prepares the site; `restore` puts it
 * back. Idempotent. Prints one JSON object.
 *
 * Cases:
 * - ar: Arabic language (right to left), created when missing, with the
 *   translation of pages and of their paragraphs.
 * - oembed: local oEmbed provider. Writes a providers list, a resource and a
 *   thumbnail in public://e2e-oembed, served by the web server of the site to
 *   itself (http://localhost), and points media.settings:oembed_providers_url
 *   to it: adding a YouTube video calls no external service.
 * - views: entityqueue enabled, view e2e_df_views (copy of content_recent:
 *   block_terms with a tags argument, block_queue with an entity_queue
 *   relationship) and queue e2e_df_queue of pages.
 * - amp: amp and vactory_amp enabled, AMP display of the pages (copy of their
 *   default display).
 * - cross_content: vactory_decoupled_cross_content enabled, cross content of
 *   the pages by their tags (field_vactory_tags).
 */

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\File\FileSystemInterface;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\language\Entity\ContentLanguageSettings;
use Drupal\node\Entity\NodeType;
use Drupal\views\Entity\View;

[$action, $case] = $extra + ['', ''];
if (!in_array($action, ['setup', 'restore'], TRUE)) {
  throw new \InvalidArgumentException('setup or restore');
}
$state = \Drupal::state();
$key = 'e2e_dynamic_field_extra.' . $case;
$saved = $state->get($key);
$module_handler = \Drupal::moduleHandler();
$installer = \Drupal::service('module_installer');
$missing = fn(array $modules) => array_values(array_filter($modules, fn($m) => !$module_handler->moduleExists($m)));
$out = ['case' => $case, 'action' => $action];

// Content translation settings of a bundle: kept, then enabled.
$translation = function (string $entity_type, string $bundle, ?array $original = NULL) {
  $settings = ContentLanguageSettings::loadByEntityTypeBundle($entity_type, $bundle);
  if ($original === NULL) {
    $kept = [
      'new' => $settings->isNew(),
      'language_alterable' => $settings->isLanguageAlterable(),
      'translatable' => (bool) $settings->getThirdPartySetting('content_translation', 'enabled', FALSE),
    ];
    $settings->setLanguageAlterable(TRUE)
      ->setThirdPartySetting('content_translation', 'enabled', TRUE)
      ->save();
    return $kept;
  }
  if ($original['new']) {
    $settings->delete();
  }
  else {
    $settings->setLanguageAlterable($original['language_alterable'])
      ->setThirdPartySetting('content_translation', 'enabled', $original['translatable'])
      ->save();
  }
  return NULL;
};

switch ("$action:$case") {
  case 'setup:ar':
    if ($saved === NULL) {
      $saved = [
        'modules' => $missing(['language', 'content_translation']),
        'created' => !ConfigurableLanguage::load('ar'),
      ];
      if ($saved['modules']) {
        $installer->install($saved['modules']);
      }
      if ($saved['created']) {
        ConfigurableLanguage::createFromLangcode('ar')->save();
      }
      $saved['translation'] = [
        'node' => $translation('node', 'vactory_page'),
        'paragraph' => $translation('paragraph', 'vactory_component'),
      ];
      $state->set($key, $saved);
    }
    $out['direction'] = ConfigurableLanguage::load('ar')->getDirection();
    $out['created'] = $saved['created'];
    break;

  case 'restore:ar':
    if ($saved !== NULL) {
      $translation('paragraph', 'vactory_component', $saved['translation']['paragraph']);
      $translation('node', 'vactory_page', $saved['translation']['node']);
      if ($saved['created']) {
        ConfigurableLanguage::load('ar')?->delete();
      }
      if ($saved['modules']) {
        $installer->uninstall($saved['modules']);
      }
    }
    break;

  case 'setup:oembed':
    $file_system = \Drupal::service('file_system');
    $dir = 'public://e2e-oembed';
    $file_system->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    // Served by the web server of the site, to PHP of the same container.
    $base = 'http://localhost/' . \Drupal::service('stream_wrapper_manager')->getViaScheme('public')->getDirectoryPath() . '/e2e-oembed';
    // 1x1 PNG, the thumbnail of the video.
    file_put_contents("$dir/thumbnail.png", base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='));
    file_put_contents("$dir/resource.json", json_encode([
      'version' => '1.0',
      'type' => 'video',
      'provider_name' => 'YouTube',
      'title' => 'E2E local oEmbed video',
      'html' => '<div data-e2e="oembed">E2E local oEmbed video</div>',
      'width' => 480,
      'height' => 270,
      'thumbnail_url' => "$base/thumbnail.png",
      'thumbnail_width' => 1,
      'thumbnail_height' => 1,
    ]));
    file_put_contents("$dir/providers.json", json_encode([
      [
        'provider_name' => 'YouTube',
        'provider_url' => 'https://www.youtube.com/',
        'endpoints' => [
          [
            'schemes' => ['https://*.youtube.com/watch*', 'https://youtu.be/*'],
            'url' => "$base/resource.json",
          ],
        ],
      ],
    ]));
    if ($saved === NULL) {
      $saved = ['oembed_providers_url' => \Drupal::config('media.settings')->get('oembed_providers_url')];
      $state->set($key, $saved);
    }
    \Drupal::configFactory()->getEditable('media.settings')->set('oembed_providers_url', "$base/providers.json")->save();
    \Drupal::keyValueExpirable('media')->delete('oembed_providers');
    \Drupal::cache()->deleteAll();
    $out['providers_url'] = "$base/providers.json";
    break;

  case 'restore:oembed':
    if ($saved !== NULL) {
      \Drupal::configFactory()->getEditable('media.settings')->set('oembed_providers_url', $saved['oembed_providers_url'])->save();
    }
    \Drupal::keyValueExpirable('media')->delete('oembed_providers');
    \Drupal::service('file_system')->deleteRecursive('public://e2e-oembed');
    \Drupal::cache()->deleteAll();
    break;

  case 'setup:views':
    if ($saved === NULL) {
      $saved = ['modules' => $missing(['entityqueue'])];
      if ($saved['modules']) {
        $installer->install($saved['modules']);
      }
      $state->set($key, $saved);
    }
    if (!EntityQueue::load('e2e_df_queue')) {
      EntityQueue::create([
        'id' => 'e2e_df_queue',
        'label' => 'E2E DF queue',
        'handler' => 'simple',
        'entity_settings' => [
          'target_type' => 'node',
          'handler' => 'default:node',
          'handler_settings' => ['target_bundles' => ['vactory_page' => 'vactory_page']],
        ],
        'queue_settings' => ['min_size' => 0, 'max_size' => 0],
      ])->save();
    }
    if (!View::load('e2e_df_views')) {
      // Two displays copied from content_recent:block_1 (published pages,
      // newest first): block_terms, the pages of the tags given as argument
      // (1+2: either), and block_queue, the pages of the queue, in its order.
      $view = View::load('content_recent')->createDuplicate();
      $view->set('id', 'e2e_df_views');
      $view->set('label', 'E2E DF views');
      $view->set('tag', 'e2e');
      $displays = $view->get('display');
      foreach (['block_terms' => 'Terms', 'block_queue' => 'Queue'] as $id => $title) {
        $displays[$id] = ['id' => $id, 'display_title' => $title] + $displays['block_1'];
      }
      $view->set('display', $displays);
      $view->save();
      $executable = View::load('e2e_df_views')->getExecutable();
      $executable->initDisplay();
      // Handlers of each display only: its own copy of the options of the
      // default display first, else addHandler() changes the default one.
      foreach (['block_terms' => ['arguments'], 'block_queue' => ['relationships', 'filters', 'sorts']] as $id => $types) {
        $handler = $executable->displayHandlers->get($id);
        foreach ($types as $type) {
          $handler->overrideOption($type, $type === 'sorts' ? [] : $handler->getOption($type));
        }
      }
      $executable->addHandler('block_terms', 'argument', 'taxonomy_index', 'tid', [
        'break_phrase' => TRUE,
        'default_action' => 'ignore',
      ]);
      $executable->addHandler('block_queue', 'relationship', 'node_field_data', 'entityqueue_relationship', [
        'limit_queue' => 'e2e_df_queue',
        'required' => TRUE,
      ]);
      $executable->addHandler('block_queue', 'filter', 'node_field_data', 'type', [
        'value' => ['vactory_page' => 'vactory_page'],
      ]);
      // Order of the queue, not the date.
      $executable->addHandler('block_queue', 'sort', 'node_field_data', 'entityqueue_relationship', [
        'order' => 'ASC',
      ]);
      $executable->save();
    }
    drupal_flush_all_caches();
    $view = View::load('e2e_df_views');
    $out['displays'] = array_keys($view->get('display'));
    $out['queue'] = 'e2e_df_queue';
    break;

  case 'restore:views':
    View::load('e2e_df_views')?->delete();
    EntityQueue::load('e2e_df_queue')?->delete();
    if ($saved !== NULL && $saved['modules']) {
      $installer->uninstall($saved['modules']);
    }
    break;

  case 'setup:amp':
    if ($saved === NULL) {
      $saved = [
        'modules' => $missing(['amp', 'vactory_amp']),
        'display' => EntityViewDisplay::load('node.vactory_page.amp')?->status(),
      ];
      if ($saved['modules']) {
        $installer->install($saved['modules']);
      }
      $state->set($key, $saved);
    }
    $display = EntityViewDisplay::load('node.vactory_page.amp');
    if (!$display) {
      // The paragraphs of the page, as on the default display.
      $display = EntityViewDisplay::load('node.vactory_page.default')->createCopy('amp');
    }
    $display->setStatus(TRUE)->save();
    drupal_flush_all_caches();
    $out['display'] = $display->id();
    break;

  case 'restore:amp':
    if ($saved !== NULL) {
      $display = EntityViewDisplay::load('node.vactory_page.amp');
      if ($saved['display'] === NULL) {
        $display?->delete();
      }
      else {
        $display?->setStatus($saved['display'])->save();
      }
      if ($saved['modules']) {
        $installer->uninstall(array_reverse($saved['modules']));
        // The base field of vactory_amp waits for cron to be purged.
        if (in_array('vactory_amp', $saved['modules'], TRUE)) {
          field_purge_batch(1000);
        }
      }
    }
    break;

  case 'setup:cross_content':
    if ($saved === NULL) {
      $saved = [
        'modules' => $missing([
          'vactory_cross_content',
          'vactory_jsonapi_cross_bundles',
          'vactory_decoupled_cross_content',
        ]),
        'settings' => NodeType::load('vactory_page')->getThirdPartySettings('vactory_cross_content'),
      ];
      if ($saved['modules']) {
        $installer->install($saved['modules']);
      }
      $state->set($key, $saved);
    }
    $type = NodeType::load('vactory_page');
    $type->setThirdPartySetting('vactory_cross_content', 'enabling', 1);
    $type->setThirdPartySetting('vactory_cross_content', 'taxonomy_field', 'field_vactory_tags');
    $type->setThirdPartySetting('vactory_cross_content', 'nombre_elements', 2);
    $type->save();
    drupal_flush_all_caches();
    break;

  case 'restore:cross_content':
    if ($saved !== NULL) {
      $type = NodeType::load('vactory_page');
      foreach (array_keys($type->getThirdPartySettings('vactory_cross_content')) as $setting) {
        $type->unsetThirdPartySetting('vactory_cross_content', $setting);
      }
      foreach ($saved['settings'] as $setting => $value) {
        $type->setThirdPartySetting('vactory_cross_content', $setting, $value);
      }
      $type->save();
      if ($saved['modules']) {
        $installer->uninstall(array_reverse($saved['modules']));
      }
    }
    break;

  default:
    throw new \InvalidArgumentException("Unknown case $case");
}

if ($action === 'restore') {
  $state->delete($key);
  drupal_flush_all_caches();
}
echo json_encode($out);
