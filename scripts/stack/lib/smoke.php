<?php

/**
 * @file
 * Smoke of a stack instance: runs each entry point of the profile once.
 *
 * Run by "stack smoke" through "drush php:script" (Redmine #71778). Reads the
 * options from the environment:
 * - SMOKE_ENABLE_ALL=1: enables the modules of the profile first, except the
 *   ones listed in scripts/stack/lib/smoke-exclude.txt;
 * - SMOKE_EXCLUDE: file of the modules not to enable (one per line, # for
 *   comments);
 * - SMOKE_REPORT: path of the JSON report to write.
 *
 * Each problem is a line "<check> | <subject> | <message>", so that two
 * reports can be compared line by line.
 */

$profile_path = \Drupal::service('extension.list.profile')->getPath('vactory_starter_kit');
$root = DRUPAL_ROOT;
$started = time();
$problems = [];
$info = [];

/**
 * Adds a problem to the list, as "<check> | <subject> | <message>".
 */
function stack_smoke_add(array &$problems, string $check, string $subject, string $message): void {
  $message = trim(preg_replace('/\s+/', ' ', strip_tags($message)));
  $problems[] = "$check | $subject | " . mb_substr($message, 0, 300);
}

// Modules of the profile: under its path.
$profile_modules = [];
foreach (\Drupal::service('extension.list.module')->getList() as $name => $extension) {
  if (str_starts_with($extension->getPath(), $profile_path . '/')) {
    $profile_modules[$name] = $extension;
  }
}
ksort($profile_modules);

// 1. Enable the modules of the profile.
if (getenv('SMOKE_ENABLE_ALL') === '1') {
  $excluded = [];
  $exclude_file = (string) getenv('SMOKE_EXCLUDE');
  foreach (is_readable($exclude_file) ? file($exclude_file) : [] as $line) {
    $line = trim(preg_replace('/#.*/', '', $line));
    if ($line !== '') {
      $excluded[$line] = TRUE;
    }
  }
  $module_handler = \Drupal::moduleHandler();
  $to_enable = array_values(array_filter(
    array_keys($profile_modules),
    fn ($m) => !isset($excluded[$m]) && !$module_handler->moduleExists($m),
  ));
  $info['modules_to_enable'] = count($to_enable);
  // One by one: one module that fails does not stop the others.
  foreach ($to_enable as $module) {
    try {
      \Drupal::service('module_installer')->install([$module]);
    }
    catch (\Throwable $e) {
      stack_smoke_add($problems, 'install', $module, get_class($e) . ': ' . $e->getMessage());
    }
  }
  drupal_flush_all_caches();
}
$enabled = array_values(array_filter(array_keys($profile_modules), fn ($m) => \Drupal::moduleHandler()->moduleExists($m)));
$info['profile_modules_enabled'] = count($enabled);

// 2. Pending updates and entity definitions.
require_once $root . '/core/includes/install.inc';
require_once $root . '/core/includes/update.inc';
drupal_load_updates();
foreach (update_get_update_list() as $module => $updates) {
  foreach (array_keys($updates['pending'] ?? []) as $n) {
    stack_smoke_add($problems, 'update', $module, "update $n pending");
  }
}
foreach (\Drupal::entityDefinitionUpdateManager()->getChangeSummary() as $entity_type => $changes) {
  foreach ($changes as $change) {
    stack_smoke_add($problems, 'entity-definitions', $entity_type, (string) $change);
  }
}

// 3. Each Ultimate Cron job of the profile, run once.
if (\Drupal::moduleHandler()->moduleExists('ultimate_cron')) {
  $jobs = \Drupal::entityTypeManager()->getStorage('ultimate_cron_job')->loadMultiple();
  $info['cron_jobs_run'] = 0;
  foreach ($jobs as $id => $job) {
    $module = $job->getModule();
    if (!isset($profile_modules[$module]) || !\Drupal::moduleHandler()->moduleExists($module)) {
      continue;
    }
    $info['cron_jobs_run']++;
    try {
      $job->run(t('Launched by stack smoke'));
      $entry = $job->loadLatestLogEntry();
      // Severity -1: no message logged, a run without error. 0 to 3:
      // emergency to error.
      $severity = $entry ? (int) $entry->severity : -1;
      if ($severity >= 0 && $severity <= 3) {
        stack_smoke_add($problems, 'cron', $id, (string) $entry->message);
      }
    }
    catch (\Throwable $e) {
      stack_smoke_add($problems, 'cron', $id, get_class($e) . ': ' . $e->getMessage());
    }
  }
}

// 4. Status report: errors.
$requirements = \Drupal::service('system.manager')->listRequirements();
foreach ($requirements as $key => $requirement) {
  if (($requirement['severity'] ?? 0) >= 2) {
    $title = (string) ($requirement['title'] ?? $key);
    $value = is_array($requirement['value'] ?? NULL) ? '' : (string) ($requirement['value'] ?? '');
    stack_smoke_add($problems, 'status-report', $key, "$title: $value");
  }
}

// 5. Drush commands declared by the enabled modules of the profile.
$declared = [];
foreach ($enabled as $module) {
  $dir = $root . '/' . $profile_modules[$module]->getPath();
  foreach (['src/Drush/Commands', 'src/Commands'] as $sub) {
    foreach (glob("$dir/$sub/*.php") ?: [] as $file) {
      $code = file_get_contents($file);
      preg_match_all('/@command\s+([\w:.-]+)/', $code, $m1);
      preg_match_all('/CLI\\\\Command\(\s*name:\s*[\'"]([\w:.-]+)[\'"]/', $code, $m2);
      foreach (array_merge($m1[1], $m2[1]) as $command) {
        $declared[$command] = $module;
      }
    }
  }
}
$info['drush_commands_declared'] = $declared;

// 6. PHP errors logged during the smoke.
if (!\Drupal::database()->schema()->tableExists('watchdog')) {
  // Without dblog, the PHP errors cannot be read: say so instead of a silent
  // pass.
  stack_smoke_add($problems, 'php', 'dblog', 'dblog is not enabled: PHP errors not checked');
}
else {
  $rows = \Drupal::database()->select('watchdog', 'w')
    ->fields('w', ['type', 'message', 'variables'])
    ->condition('timestamp', $started, '>=')
    ->condition('severity', 3, '<=')
    ->condition('type', 'php')
    ->execute();
  foreach ($rows as $row) {
    $variables = @unserialize($row->variables, ['allowed_classes' => FALSE]) ?: [];
    $message = strtr($row->message, array_map(fn ($v) => is_scalar($v) ? (string) $v : '', $variables));
    stack_smoke_add($problems, 'php', $row->type, $message);
  }
}

$problems = array_values(array_unique($problems));
sort($problems);
$report = [
  'date' => date('c'),
  'profile_commit' => trim((string) @shell_exec('git -C ' . escapeshellarg($root . '/' . $profile_path) . ' rev-parse --short HEAD 2>/dev/null')),
  'info' => $info,
  'problems' => $problems,
];
$path = getenv('SMOKE_REPORT') ?: '/tmp/stack-smoke.json';
file_put_contents($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
echo json_encode(['problems' => count($problems), 'report' => $path]) . "\n";
