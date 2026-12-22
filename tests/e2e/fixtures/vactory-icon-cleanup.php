<?php

/**
 * @file
 * Puts vactory_icon back as vactory-icon-setup.php found it (Redmine #73021).
 *
 * Deletes the pages and the archives of the parcours and the files it wrote,
 * then restores the module state, its settings and the files of
 * public://vactory_icon.
 */

$file_system = \Drupal::service('file_system');
$storage = \Drupal::entityTypeManager()->getStorage('node');
$ids = $storage->getQuery()->accessCheck(FALSE)->condition('title', 'E2E icones ', 'STARTS_WITH')->execute();
$storage->delete($storage->loadMultiple($ids));
$files = \Drupal::entityTypeManager()->getStorage('file');
$fids = $files->getQuery()->accessCheck(FALSE)->condition('filename', 'e2e-icomoon-', 'STARTS_WITH')->execute();
$files->delete($files->loadMultiple($fids));
foreach (['public://e2e-escape.css', 'public://vactory_icon/e2e-shell.php'] as $uri) {
  $file_system->delete($uri);
}

$original = \Drupal::state()->get('e2e_vactory_icon_original');
if (!is_array($original)) {
  return;
}
$file_system->deleteRecursive('public://vactory_icon');
$backup = 'temporary://e2e-vactory-icon-backup';
if ($original['files']) {
  $file_system->mkdir('public://vactory_icon', NULL, TRUE);
  foreach ($file_system->scanDirectory($backup, '/.*/') as $file) {
    $target = 'public://vactory_icon' . substr($file->uri, strlen($backup));
    $file_system->mkdir(dirname($target), NULL, TRUE);
    $file_system->copy($file->uri, $target, TRUE);
  }
}
$file_system->deleteRecursive($backup);
if ($original['enabled']) {
  \Drupal::configFactory()->getEditable('vactory_icon.settings')->setData($original['settings'])->save();
}
else {
  \Drupal::service('module_installer')->uninstall(['vactory_icon']);
}
\Drupal::state()->delete('e2e_vactory_icon_original');
drupal_flush_all_caches();
