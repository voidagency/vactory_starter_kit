<?php

/**
 * @file
 * Puts the site back after the Dynamic Field parcours (Redmine #73141).
 *
 * Run by `drush php:script`. Undoes dynamic-field-setup.php: deletes the
 * target page and term, the copies of the test templates, restores the
 * settings of vactory_dynamic_field, and uninstalls the modules the setup
 * enabled. Without saved state: nothing to do.
 */

use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;

$state = \Drupal::state();
$saved = $state->get('e2e_dynamic_field_original');
if ($saved === NULL) {
  echo json_encode(['cleaned' => FALSE]);
  return;
}

if (!empty($saved['entities']['node']) && ($node = Node::load($saved['entities']['node']))) {
  $node->delete();
}
if (!empty($saved['entities']['term']) && ($term = Term::load($saved['entities']['term']))) {
  $term->delete();
}

$file_system = \Drupal::service('file_system');
foreach (['e2e_all_fields', 'e2e_listing_fields', 'e2e_group_file'] as $name) {
  $file_system->deleteRecursive('private://volatile-df/' . $name);
}

\Drupal::configFactory()->getEditable('vactory_dynamic_field.settings')
  ->setData($saved['settings'])
  ->save();

if (!empty($saved['modules'])) {
  // The volatile module first: it does not depend on the default widgets.
  \Drupal::service('module_installer')->uninstall($saved['modules']);
}

$state->delete('e2e_dynamic_field_original');
drupal_flush_all_caches();
echo json_encode(['cleaned' => TRUE, 'uninstalled' => $saved['modules']]);
