<?php

/**
 * @file
 * Prints the stored block.block.socialmedialinks and its schema errors.
 *
 * Read by social-media-links-block.spec.ts (Redmine #72409) after the block
 * form is saved: one JSON object with the settings and the result of the
 * schema check (TRUE when the config matches its schema).
 */

use Drupal\Core\Config\Schema\SchemaCheckTrait;

$check = new class() {
  use SchemaCheckTrait;

  /**
   * Checks a config against its schema.
   */
  public function run(string $name, array $data): bool|array {
    return $this->checkConfigSchema(\Drupal::service('config.typed'), $name, $data);
  }

};
$data = \Drupal::config('block.block.socialmedialinks')->getRawData();
echo json_encode([
  'settings' => $data['settings'],
  'schema' => $check->run('block.block.socialmedialinks', $data),
]);
