<?php

/**
 * @file
 * State of the parcours vactory-icon-icomoon.spec.ts (Redmine #73021).
 *
 * Run by `drush php:script`. Keeps what vactory-icon-cleanup.php needs to put
 * the site back (module enabled or not, vactory_icon.settings, files of
 * public://vactory_icon), enables vactory_icon with the Icomoon provider, then
 * prints one JSON object with two archives built from the Icomoon package
 * shipped with the module (base64): a legitimate one, with the class prefix
 * `icon-` the provider uses, and one with a path out of the folder.
 */

use Drupal\Core\File\FileSystemInterface;

$file_system = \Drupal::service('file_system');
$enabled = \Drupal::moduleHandler()->moduleExists('vactory_icon');
$backup = 'temporary://e2e-vactory-icon-backup';
$file_system->deleteRecursive($backup);
if (is_dir('public://vactory_icon')) {
  $file_system->prepareDirectory($backup, FileSystemInterface::CREATE_DIRECTORY);
  foreach ($file_system->scanDirectory('public://vactory_icon', '/.*/') as $file) {
    $target = $backup . substr($file->uri, strlen('public://vactory_icon'));
    $directory = dirname($target);
    $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
    $file_system->copy($file->uri, $target, TRUE);
  }
}
\Drupal::state()->set('e2e_vactory_icon_original', [
  'enabled' => $enabled,
  'settings' => $enabled ? \Drupal::config('vactory_icon.settings')->getRawData() : NULL,
  'files' => is_dir($backup),
]);

if (!$enabled) {
  \Drupal::service('module_installer')->install(['vactory_icon']);
}
\Drupal::configFactory()->getEditable('vactory_icon.settings')
  ->set('provider_plugin', 'icomoon_icon_provider')
  ->save();
// The provider adds the stylesheet of the icons to the picker library when
// the library is discovered.
drupal_flush_all_caches();

$package = \Drupal::service('extension.list.module')->getPath('vactory_icon') . '/libraries/fontIconPicker/icomoon';
$build = function (array $extra, bool $empty_selection) use ($package): string {
  $path = tempnam(sys_get_temp_dir(), 'e2e-icomoon');
  $zip = new \ZipArchive();
  $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
  $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($package, \FilesystemIterator::SKIP_DOTS));
  foreach ($iterator as $file) {
    $name = substr($file->getPathname(), strlen($package) + 1);
    $contents = file_get_contents($file->getPathname());
    if ($name === 'style.css') {
      // The demo package uses the prefix icomoon-, a package from the
      // Icomoon app the prefix icon- the provider expects.
      $contents = str_replace('icomoon-', 'icon-', $contents);
    }
    if ($name === 'selection.json' && $empty_selection) {
      $contents = '{"icons":[]}';
    }
    $zip->addFromString($name, $contents);
  }
  foreach ($extra as $name => $contents) {
    $zip->addFromString($name, $contents);
  }
  $zip->close();
  $data = base64_encode(file_get_contents($path));
  unlink($path);
  return $data;
};

echo json_encode([
  'valid' => $build([], FALSE),
  'refused' => $build(['../e2e-escape.css' => 'body{}', 'e2e-shell.php' => '<?php echo 1;'], TRUE),
]);
