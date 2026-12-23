<?php

/**
 * @file
 * Removes what core-replacements-setup.php created for a run.
 *
 * Run by `drush php:script core-replacements-cleanup.php <run id>`.
 */

use Drupal\block\Entity\Block;
use Drupal\field\Entity\FieldStorageConfig;

$run = $extra[0] ?? '';
if (!preg_match('/^e2e[0-9a-f]{6}$/', $run)) {
  throw new \InvalidArgumentException('Run id expected.');
}
$entity_type_manager = \Drupal::entityTypeManager();
Block::load($run . '_block')?->delete();
foreach ([
  'node' => ['title' => ['Page ' . $run, 'Listed ' . $run]],
  'block_content' => ['info' => ['Block ' . $run]],
  'consumer' => ['client_id' => [$run . '_client']],
  'user' => ['name' => [$run . '_user']],
] as $entity_type => $properties) {
  foreach ($properties as $property => $values) {
    foreach ($values as $value) {
      $storage = $entity_type_manager->getStorage($entity_type);
      $storage->delete($storage->loadByProperties([$property => $value]));
    }
  }
}
FieldStorageConfig::loadByName('node', 'field_' . $run)?->delete();
\Drupal::service('file_system')->deleteRecursive('private://volatile-df/' . $run);
$routes = \Drupal::state()->get('e2e_core_replacements.routes.' . $run);
if ($routes !== NULL) {
  \Drupal::configFactory()->getEditable('vactory_decoupled.settings')->set('routes', $routes)->save();
  \Drupal::state()->delete('e2e_core_replacements.routes.' . $run);
}
print 'cleaned ' . $run;
