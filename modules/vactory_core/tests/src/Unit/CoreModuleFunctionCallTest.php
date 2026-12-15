<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The profile calls no procedural function of a core module that is gone.
 *
 * Drupal 11 turns the hooks of core modules into classes and removes their
 * functions: field_cron() no longer exists in Drupal 11.4, and the modules
 * that called it on uninstall failed with "Call to undefined function"
 * (Redmine #72284). A hook implementation of core is not an API: calling
 * <core module>_cron() is refused on any core version. Any other call to a
 * <core module>_*() function must name a function the core on disk defines.
 *
 * Functions that core deprecates and removes in Drupal 13 are refused too,
 * whatever the core on disk (Redmine #72292). On Drupal 10, their replacement
 * does not exist yet: only \Drupal\vactory_core\CoreCompat calls them, as a
 * fallback.
 *
 * @group vactory_core
 */
class CoreModuleFunctionCallTest extends UnitTestCase {

  /**
   * Extensions of the PHP files of the profile.
   */
  private const PHP_FILES = '/\.(php|module|install|inc|profile|theme)$/';

  /**
   * Tokens before a name that make it something else than a function call.
   */
  private const NOT_A_CALL = [
    T_OBJECT_OPERATOR,
    T_NULLSAFE_OBJECT_OPERATOR,
    T_DOUBLE_COLON,
    T_FUNCTION,
    T_NEW,
    T_CONST,
  ];

  /**
   * Deprecated core functions, removed from Drupal 13, and their replacement.
   */
  private const DEPRECATED = [
    'filter_fallback_format' => 'FilterFormatRepositoryInterface::getFallbackFormatId()',
    'node_is_page' => 'the route match, or the view mode',
    'node_type_get_names' => "entity_type.bundle.info getBundleInfo('node')",
    'system_region_list' => 'CoreCompat::visibleRegions()',
    'text_summary' => 'CoreCompat::textSummary()',
    'user_cancel_url' => 'CoreCompat::userCancelUrl()',
    'user_load_by_mail' => "user storage loadByProperties(['mail' => ...])",
    'user_load_by_name' => "user storage loadByProperties(['name' => ...])",
    'user_pass_rehash' => 'CoreCompat::userPassRehash()',
    'views_embed_view' => "a '#type' => 'view' render element",
  ];

  /**
   * The only file allowed to call a deprecated function, on older cores.
   */
  private const COMPAT_FILE = 'modules/vactory_core/src/CoreCompat.php';

  /**
   * Functions defined by each core module, keyed by module name.
   *
   * @var array
   */
  private array $coreFunctions = [];

  /**
   * Functions defined in core/includes (file_*(), module_*()...).
   *
   * @var array
   */
  private array $includeFunctions = [];

  /**
   * Names of the non-core extensions on disk (contrib, profile).
   *
   * @var array
   */
  private array $otherExtensions = [];

  /**
   * No call to a cron hook or to a missing function of a core module.
   */
  public function testNoCallToMissingCoreModuleFunction(): void {
    $profile = dirname(__DIR__, 5);
    $this->coreFunctions = $this->coreModuleFunctions($this->root . '/core/modules');
    $includes = glob($this->root . '/core/includes/*.inc');
    $this->includeFunctions = $this->definedFunctions($includes);
    $this->otherExtensions = $this->extensionNames([
      $this->root . '/modules',
      $profile,
    ]);
    // Functions of PHP (file_exists(), filter_var()) and of the profile.
    $internal = array_fill_keys(get_defined_functions()['internal'], TRUE);
    $defined = [];
    $calls = [];
    foreach ($this->phpFiles($profile, TRUE) as $path) {
      $relative = substr($path, strlen($profile) + 1);
      [$file_defined, $file_calls] = $this->scan(file_get_contents($path));
      $defined += $file_defined;
      foreach ($file_calls as $name => $line) {
        $calls[] = [$name, "$relative:$line"];
      }
    }
    $found = [];
    foreach ($calls as [$name, $where]) {
      $problem = isset($defined[$name]) || isset($internal[$name]) ? NULL : $this->problem($name, $where);
      if ($problem !== NULL) {
        $found[] = "$where $name(): $problem";
      }
    }
    sort($found);
    $this->assertSame([], $found, 'Calls to functions of core modules that are hook implementations, deprecated or missing in this core: use the service or class of core that replaces them.');
  }

  /**
   * Checks a called function against the core module that owns it.
   *
   * @param string $name
   *   The called function, lower case.
   * @param string $where
   *   The file and line of the call, relative to the profile.
   *
   * @return string|null
   *   Why the call is refused, NULL if it is not.
   */
  private function problem(string $name, string $where): ?string {
    if (isset(self::DEPRECATED[$name]) && !str_starts_with($where, self::COMPAT_FILE . ':')) {
      return 'deprecated, removed from Drupal 13: use ' . self::DEPRECATED[$name];
    }
    $module = $this->owningCoreModule($name);
    if ($module === NULL) {
      return NULL;
    }
    if ($name === $module . '_cron') {
      return "hook_cron() implementation of $module";
    }
    if (!isset($this->coreFunctions[$module][$name]) && !isset($this->includeFunctions[$name])) {
      return "not defined by core module $module";
    }
    return NULL;
  }

  /**
   * Finds the core module whose name prefixes a function name.
   *
   * @param string $name
   *   The function name, lower case.
   *
   * @return string|null
   *   The core module, or NULL if the longest extension name that prefixes
   *   the function is not a core module (views_bulk_operations_*()).
   */
  private function owningCoreModule(string $name): ?string {
    $owner = NULL;
    $longest = 0;
    foreach ([$this->coreFunctions, $this->otherExtensions] as $index => $extensions) {
      foreach (array_keys($extensions) as $extension) {
        $length = strlen($extension);
        if ($length > $longest && str_starts_with($name, $extension . '_')) {
          $longest = $length;
          $owner = $index === 0 ? $extension : NULL;
        }
      }
    }
    return $owner;
  }

  /**
   * Lists the functions a PHP source defines and calls.
   *
   * @param string $source
   *   The PHP source.
   *
   * @return array
   *   Defined functions (name => TRUE), called functions (name => line).
   */
  private function scan(string $source): array {
    $tokens = array_values(array_filter(
      \PhpToken::tokenize($source),
      static fn(\PhpToken $token) => !$token->isIgnorable(),
    ));
    $defined = [];
    $calls = [];
    foreach ($tokens as $i => $token) {
      $next = $tokens[$i + 1] ?? NULL;
      if (!$token->is([T_STRING, T_NAME_FULLY_QUALIFIED]) || !$next?->is('(')) {
        continue;
      }
      $name = strtolower(ltrim($token->text, '\\'));
      $previous = $tokens[$i - 1] ?? NULL;
      if ($previous?->is(T_FUNCTION)) {
        $defined[$name] = TRUE;
      }
      elseif (!$previous?->is(self::NOT_A_CALL)) {
        $calls[$name] ??= $token->line;
      }
    }
    return [$defined, $calls];
  }

  /**
   * Lists the functions defined by each core module.
   *
   * @param string $directory
   *   The core/modules directory.
   *
   * @return array
   *   Function names (name => TRUE), keyed by module name.
   */
  private function coreModuleFunctions(string $directory): array {
    $functions = [];
    foreach (glob($directory . '/*/*.info.yml') as $info) {
      $module = basename($info, '.info.yml');
      $functions[$module] = $this->definedFunctions($this->phpFiles(dirname($info)));
    }
    return $functions;
  }

  /**
   * Lists the functions defined in PHP files.
   *
   * @param string[] $paths
   *   The PHP files.
   *
   * @return array
   *   Function names, lower case (name => TRUE).
   */
  private function definedFunctions(array $paths): array {
    $functions = [];
    foreach ($paths as $path) {
      preg_match_all('/^\s*function\s+(\w+)\s*\(/mi', file_get_contents($path), $matches);
      $functions += array_fill_keys(array_map('strtolower', $matches[1]), TRUE);
    }
    return $functions;
  }

  /**
   * Lists the extension names found under directories.
   *
   * @param string[] $directories
   *   Directories to search for *.info.yml files.
   *
   * @return array
   *   Extension names (name => TRUE).
   */
  private function extensionNames(array $directories): array {
    $names = [];
    foreach ($directories as $directory) {
      if (!is_dir($directory)) {
        continue;
      }
      $files = new \RegexIterator(
        new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS)),
        '/\.info\.yml$/'
      );
      foreach ($files as $file) {
        $names[basename($file->getPathname(), '.info.yml')] = TRUE;
      }
    }
    return $names;
  }

  /**
   * Lists the PHP files under a directory, vendor code excepted.
   *
   * @param string $directory
   *   The directory.
   * @param bool $with_tests
   *   Whether to list the files of tests directories.
   *
   * @return string[]
   *   File paths.
   */
  private function phpFiles(string $directory, bool $with_tests = FALSE): array {
    $paths = [];
    $skip = $with_tests ? '@/(\.git|vendor|node_modules)/@' : '@/(\.git|vendor|node_modules|tests)/@';
    $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
      $path = $file->getPathname();
      if (preg_match(self::PHP_FILES, $path) && !preg_match($skip, $path)) {
        $paths[] = $path;
      }
    }
    return $paths;
  }

}
