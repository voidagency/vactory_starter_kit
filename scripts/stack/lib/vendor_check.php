<?php

/**
 * @file
 * Checks that a Drupal source vendor/ satisfies the profile constraints.
 *
 * Usage: php vendor_check.php <profile composer.json> <source project dir>
 *   [<blocking package>...]
 *
 * The stack copies vendor/ from the Drupal source project
 * (VACTORY_DRUPAL_SRC); a branch of the profile whose constraints that
 * vendor/ does not satisfy failed much later, in drush updb (simple_oauth 6
 * against a source in simple_oauth 5, Redmine #72198). Prints one line per
 * package that is missing or whose installed version does not satisfy the
 * constraint of the profile, prefixed "BLOCKING" for the packages given
 * after the paths. Exits 1 if a blocking package is concerned, 0 otherwise:
 * the branch 3.x is often ahead of the source project on other packages,
 * which only warns. Exits 2 if a file cannot be read.
 */

use Composer\Semver\Semver;

[, $composer_json, $source] = $argv + [NULL, NULL, NULL];
$blocking = array_map('strtolower', array_slice($argv, 3));
if (!$composer_json || !$source) {
  fwrite(STDERR, "usage: vendor_check.php <profile composer.json> <source project dir>\n");
  exit(2);
}
$installed_json = $source . '/vendor/composer/installed.json';
$profile = json_decode((string) @file_get_contents($composer_json), TRUE);
$installed = json_decode((string) @file_get_contents($installed_json), TRUE);
if (!is_array($profile) || !is_array($installed) || !is_file($source . '/vendor/autoload.php')) {
  fwrite(STDERR, "cannot read $composer_json or $installed_json\n");
  exit(2);
}
// composer/semver of the source project, as composer would compare.
require $source . '/vendor/autoload.php';
if (!class_exists(Semver::class)) {
  fwrite(STDERR, "composer/semver missing from $source/vendor\n");
  exit(2);
}

$versions = [];
foreach ($installed['packages'] ?? $installed as $package) {
  $versions[strtolower($package['name'])] = $package['version_normalized'] ?? $package['version'];
}

$bad = [];
foreach ($profile['require'] ?? [] as $name => $constraint) {
  // Platform requirements are not packages of vendor/.
  if ($name === 'php' || str_starts_with($name, 'ext-') || str_starts_with($name, 'lib-')) {
    continue;
  }
  $prefix = in_array(strtolower($name), $blocking, TRUE) ? 'BLOCKING ' : '';
  $version = $versions[strtolower($name)] ?? NULL;
  if ($version === NULL) {
    $bad[$name] = "$prefix$name $constraint : absent";
    continue;
  }
  // A dev branch is not compared with a version constraint.
  if (str_starts_with($version, 'dev-')) {
    continue;
  }
  try {
    $ok = Semver::satisfies($version, preg_replace('/@[a-z]+/', '', $constraint));
  }
  catch (\UnexpectedValueException) {
    // A dev branch or an alias that semver cannot compare: not judged here.
    continue;
  }
  if (!$ok) {
    $bad[$name] = "$prefix$name $constraint : installé $version";
  }
}
foreach ($bad as $line) {
  echo $line, "\n";
}
exit(array_intersect(array_map('strtolower', array_keys($bad)), $blocking) ? 1 : 0);
