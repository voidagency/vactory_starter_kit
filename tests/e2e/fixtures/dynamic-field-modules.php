<?php

/**
 * @file
 * Modules of a Dynamic Field parcours (Redmine #73141).
 *
 * Run by `drush php:script dynamic-field-modules.php -- enable a,b` : installs
 * the listed modules that are not enabled, and prints them (the spec gives
 * them back to `restore`); `-- restore a,b` uninstalls the listed modules.
 */

[$action, $list] = $extra + ['', ''];
$modules = array_values(array_filter(explode(',', (string) $list)));
$installer = \Drupal::service('module_installer');
if ($action === 'enable') {
  $missing = array_values(array_filter($modules, fn($m) => !\Drupal::moduleHandler()->moduleExists($m)));
  if ($missing) {
    $installer->install($missing);
  }
  echo json_encode(['enabled' => $missing]);
}
elseif ($action === 'restore') {
  if ($modules) {
    $installer->uninstall($modules);
  }
  echo json_encode(['uninstalled' => $modules]);
}
else {
  throw new \InvalidArgumentException('enable or restore');
}
