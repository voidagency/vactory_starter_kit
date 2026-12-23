<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Each hook_requirements() of the profile has its object-oriented hook.
 *
 * From Drupal 11.3, the status report runs hook_runtime_requirements() and
 * hook_update_requirements(), implemented by hook classes; a procedural
 * hook_requirements() without #[LegacyRequirementsHook] is deprecated, and no
 * longer run in Drupal 13. The procedural function stays for the earlier
 * versions, marked; its lines are reported by the hook class (Redmine #73034,
 * #73173, #73149).
 *
 * @group vactory_core
 */
class RequirementsHooksTest extends UnitTestCase {

  /**
   * Extensions of the files that implement procedural hooks.
   */
  private const EXTENSIONS = ['install', 'module', 'profile'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules'];

  /**
   * Object-oriented hooks that replace hook_requirements(), by phase.
   */
  private const REPLACEMENTS = [
    'runtime_requirements',
    'update_requirements',
  ];

  /**
   * Each hook_requirements() is marked and has its hook class.
   */
  public function testRequirementsHooksHaveTheirHookClass(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      $module = pathinfo($path, PATHINFO_FILENAME);
      $pattern = '/^((?:#\[[^\n]*\]\n)*)function (' . preg_quote($module, '/') . '_requirements(?:_alter)?)\(/m';
      if (!preg_match_all($pattern, file_get_contents($path), $matches, PREG_SET_ORDER)) {
        continue;
      }
      $relative = substr($path, strlen($root) + 1);
      foreach ($matches as [, $attributes, $function]) {
        if (!preg_match('/^#\[(\\\\?Drupal\\\\Core\\\\Hook\\\\Attribute\\\\)?LegacyRequirementsHook\]$/m', $attributes)) {
          $found[] = "$relative: $function() without #[LegacyRequirementsHook]";
        }
        $suffix = str_ends_with($function, '_alter') ? '_alter' : '';
        if (!$this->hasHookClass(dirname($path), $suffix)) {
          $found[] = "$relative: $function() without a hook class (#[Hook('runtime_requirements$suffix')] or #[Hook('update_requirements$suffix')] in src/Hook)";
        }
      }
    }
    $this->assertSame([], $found, 'hook_requirements() of the profile not converted to the hook classes of Drupal 11.3.');
  }

  /**
   * Whether a class of src/Hook implements a replacement of the hook.
   */
  private function hasHookClass(string $module_directory, string $suffix): bool {
    $directory = $module_directory . '/src/Hook';
    if (!is_dir($directory)) {
      return FALSE;
    }
    $hooks = implode('|', array_map(fn($hook) => preg_quote($hook . $suffix, '/'), self::REPLACEMENTS));
    $pattern = "/#\\[Hook\\(\\s*(?:hook:\\s*)?'($hooks)'/";
    foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
      if ($file->getExtension() === 'php' && preg_match($pattern, file_get_contents($file->getPathname()))) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Lists the files searched under the given directory.
   */
  private function files(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return in_array($file->getExtension(), self::EXTENSIONS, TRUE);
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
