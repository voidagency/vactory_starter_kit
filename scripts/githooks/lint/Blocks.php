<?php

/**
 * @file
 * Pre-commit check: blocks of the profile declare their cacheability.
 */

use PHP_CodeSniffer\Runner;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Reporter;
use PHP_CodeSniffer\Files\DummyFile;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Finder\SplFileInfo;

// vendor/ given by the pre-commit hook (Redmine #72411), else this tree's.
$vendor = getenv('VACTORY_HOOK_VENDOR') ?: dirname(__DIR__, 3) . '/vendor';
require_once $vendor . '/squizlabs/php_codesniffer/autoload.php';

$root = dirname(dirname(dirname(__DIR__)));

// Block files of the profile, in the modules and in their submodules
// (Redmine #73249).
$blockPathPattern = '#^modules/([^/]+/)+src/Plugin/Block/[^/]+\.php$#';

// The files of the commit, given by the pre-commit hook: only the block
// files among them are checked (Redmine #73249). Without arguments, all
// block files of the profile are checked, as when run by hand.
$paths = array_slice($argv, 1);
$files = [];

if ($paths !== []) {
  foreach ($paths as $path) {
    // Absolute paths of the repository are made relative.
    if (str_starts_with($path, $root . '/')) {
      $path = substr($path, strlen($root) + 1);
    }
    if (preg_match($blockPathPattern, $path)) {
      $files[] = $path;
    }
  }
}
else {
  $finder = new Finder();
  $finder->files()
    ->ignoreUnreadableDirs()
    ->ignoreDotFiles(TRUE)
    ->ignoreVCS(TRUE)
    ->filter(function (SplFileInfo $file) {
          return $file->isReadable();
    })
    ->name('*.php')
    // Paths are relative to the scanned directory, without "modules/".
    ->path('#^([^/]+/)+src/Plugin/Block/[^/]+\.php$#')
    ->in($root . '/modules');

  foreach ($finder as $file) {
    $files[] = $file->getRealPath();
  }
}

if (empty($files)) {
  return 0;
}

// The custom standard of this check, given by its path.
$config = [
  'standard' => __DIR__ . '/BlocksStandard',
];
$runner = new Runner();
// The standard is given by its path: no installed_paths change, which
// would stay in CodeSniffer.conf and break phpcs run by hand (Redmine #73035).
$runner->config = new Config(['dummy'], FALSE);
$runner->config->explain = TRUE;

$runner->config->standards = [$config['standard']];
$runner->init();

$runner->config->reports      = ['summary' => NULL, 'full' => NULL];
$runner->config->verbosity    = 0;
$runner->config->showProgress = FALSE;
$runner->config->interactive  = FALSE;
$runner->config->cache        = FALSE;
$runner->config->showSources  = TRUE;

// Create the reporter, using the hard-coded settings from above.
$runner->reporter = new Reporter($runner->config);

foreach ($files as $file_path) {
  $file = new DummyFile(file_get_contents($file_path), $runner->ruleset, $runner->config);
  // var_dump(file_get_contents($file_path));
  $file->path = $file_path;
  $runner->processFile($file);
}

if ($runner->reporter->totalErrors !== 0 || $runner->reporter->totalWarnings !== 0) {
  $runner->reporter->printReports();
  die(1);
}
