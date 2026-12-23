<?php

/**
 * @file
 * State of the Dynamic Field parcours (Redmine #73141).
 *
 * Run by `drush php:script` before the specs that use the test templates.
 * Keeps what dynamic-field-cleanup.php needs to put the site back, then:
 * - enables dblog (the specs read the PHP entries of the log), and
 * - enables vactory_dynamic_field_volatile (its platform reads the widgets of
 *   private://volatile-df) and vactory_dynamic_field_default;
 * - copies the test templates of fixtures/dynamic-field into it; a field whose
 *   form element is not defined on the site is removed from the copy, and
 *   listed in the output;
 * - creates a published target page and a tags term (autocomplete fields).
 *
 * Prints one JSON object: widgets, removed fields, target page and term.
 * Idempotent: a second run reuses the saved state.
 */

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\File\FileSystemInterface;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\vactory_dynamic_field_volatile\Plugin\vactory_dynamic_field\Platform\VactoryDynamicFieldVolatile;

$state = \Drupal::state();
$saved = $state->get('e2e_dynamic_field_original');
$module_handler = \Drupal::moduleHandler();
if ($saved === NULL) {
  $saved = [
    'modules' => array_values(array_filter(
      ['vactory_dynamic_field_volatile', 'vactory_dynamic_field_default', 'dblog'],
      fn($m) => !$module_handler->moduleExists($m),
    )),
    'settings' => \Drupal::config('vactory_dynamic_field.settings')->getRawData(),
    'entities' => [],
  ];
}
if ($saved['modules']) {
  \Drupal::service('module_installer')->install($saved['modules']);
}

$file_system = \Drupal::service('file_system');
$element_info = \Drupal::service('plugin.manager.element_info');
$source = dirname(__FILE__) . '/dynamic-field';
$target = VactoryDynamicFieldVolatile::widgetsDirectory($file_system);
$widgets = [];
$removed = [];
// Every template of fixtures/dynamic-field.
foreach (array_map('basename', glob("$source/*", GLOB_ONLYDIR)) as $name) {
  $settings = Yaml::decode(file_get_contents("$source/$name/settings.yml"));
  foreach (['fields', 'extra_fields'] as $section) {
    foreach ($settings[$section] ?? [] as $key => $field) {
      $group = str_starts_with($key, 'group_') ? $field : [$key => $field];
      foreach ($group as $sub => $info) {
        if (!is_array($info) || !isset($info['type'])) {
          continue;
        }
        $type = $info['type'];
        $known = in_array($type, ['text', 'image', 'file', 'video', 'remote_video'], TRUE) || $element_info->hasDefinition($type);
        if (!$known) {
          $removed[] = "$name:$section.$key" . ($group === $field ? ".$sub" : '') . " ($type)";
          if ($group === $field) {
            unset($settings[$section][$key][$sub]);
          }
          else {
            unset($settings[$section][$key]);
          }
        }
      }
    }
  }
  $dir = "$target/$name";
  $file_system->prepareDirectory($dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
  file_put_contents("$dir/settings.yml", Yaml::encode($settings));
  // Twig templates: template.html.twig, and template.amp.html.twig if any.
  foreach (glob("$source/$name/*.twig") as $twig) {
    copy($twig, "$dir/" . basename($twig));
  }
  $widgets[$name] = 'vactory_dynamic_field_volatile:' . $name;
}

// Target page and term of the autocomplete fields.
$entities = $saved['entities'];
$node = isset($entities['node']) ? Node::load($entities['node']) : NULL;
if (!$node) {
  $node = Node::create([
    'type' => 'vactory_page',
    'title' => 'E2E DF target ' . \Drupal::time()->getRequestTime(),
    'status' => 1,
    'langcode' => 'en',
  ]);
  // Content moderation, when active, publishes through the state only.
  if ($node->hasField('moderation_state')) {
    $node->set('moderation_state', 'published');
  }
  $node->save();
  $entities['node'] = $node->id();
}
$term = isset($entities['term']) ? Term::load($entities['term']) : NULL;
if (!$term) {
  $term = Term::create([
    'vid' => 'tags',
    'name' => 'E2E DF term ' . \Drupal::time()->getRequestTime(),
    'langcode' => 'en',
  ]);
  $term->save();
  $entities['term'] = $term->id();
}
$saved['entities'] = $entities;
$state->set('e2e_dynamic_field_original', $saved);
drupal_flush_all_caches();

echo json_encode([
  'widgets' => $widgets,
  'removed' => $removed,
  'node' => ['id' => (string) $node->id(), 'title' => $node->label()],
  'term' => ['id' => (string) $term->id(), 'name' => $term->label()],
  'enabled' => $saved['modules'],
]);
