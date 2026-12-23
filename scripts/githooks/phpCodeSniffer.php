<?php

/**
 * @file
 * Pre-commit check: Drupal coding standard (coder) on the given files.
 */

use PHP_CodeSniffer\Runner;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Reporter;
use PHP_CodeSniffer\Files\DummyFile;

// vendor/ given by the pre-commit hook (main checkout for a tree without
// vendor/, Redmine #72411), else the one of this tree.
$vendor = getenv('VACTORY_HOOK_VENDOR') ?: dirname(__DIR__, 2) . '/vendor';
require_once $vendor . '/squizlabs/php_codesniffer/autoload.php';


$files = [];
if (isset($argc)) {
  for ($i = 1; $i < $argc; $i++) {
    $files[] = $argv[$i];
  }
  if (empty($files)) {
    return 0;
  }
  // Drupal standard of coder.
  $config = [
    'standard' => $vendor . '/drupal/coder/coder_sniffer/Drupal',
  ];
  $runner = new Runner();
  $runner->config = new Config(['dummy'], FALSE);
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
    $file->path = $file_path;

    $runner->processFile($file);
  }
  if ($runner->reporter->totalErrors !== 0 || $runner->reporter->totalWarnings !== 0) {
    $runner->reporter->printReports();
    die(1);
  }
}
