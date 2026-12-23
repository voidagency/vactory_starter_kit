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

$finder = new Finder();
$finder->files()
  ->ignoreUnreadableDirs()
  ->ignoreDotFiles(TRUE)
  ->ignoreVCS(TRUE)
  ->filter(function (SplFileInfo $file) {
        return $file->isReadable();
  })
  ->name(sprintf('/\\.(%s)$/', implode('|', ['php'])))
  // Blocks of submodules not checked yet: Redmine #73249.
  ->in(dirname(dirname(dirname(__DIR__))) . '/modules/*/src/Plugin/Block');

if (!$finder->hasResults()) {
  return 0;
}

$files = [];
foreach ($finder as $file) {
  $absoluteFilePath = $file->getRealPath();
  $files[] = $absoluteFilePath;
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
