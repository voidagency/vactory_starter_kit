<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Every library of the profile declares the core libraries its JS uses.
 *
 * From Drupal 11.5, the core orders the libraries by their declared
 * dependencies only (https://www.drupal.org/node/3467489): core/jquery,
 * core/drupal and core/once are no longer sure to be loaded first. A library
 * whose JS uses Drupal, drupalSettings, jQuery ($) or once() without declaring
 * the core library that defines it breaks in the browser ("Drupal is not
 * defined") (Redmine #72975).
 *
 * The dependency may be declared directly or through another library (of the
 * profile, of the core, or of a contrib module found in the Drupal root),
 * followed transitively. A library that cannot be read (contrib module not
 * found, library built in code) provides nothing.
 *
 * The JS is read as declared: local files of the library, minified ones
 * included; external URLs and absolute paths (/libraries/…) are not read.
 * Comments are left out. "$(" or "$." counts as jQuery unless the file defines
 * its own "$" (a variable or a parameter).
 *
 * Not checked: the libraries of the themes and custom modules of the projects,
 * and the libraries defined in code (hook_library_info_build()).
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/library-core-dependencies.txt.
 *
 * @group vactory_core
 */
class LibraryCoreDependenciesTest extends UnitTestCase {

  /**
   * Global of the JS => core library that defines it.
   */
  private const GLOBALS = [
    'Drupal' => 'core/drupal',
    'drupalSettings' => 'core/drupalSettings',
    'jQuery' => 'core/jquery',
    'once' => 'core/once',
  ];

  /**
   * Library definitions read so far, keyed by extension then library name.
   *
   * @var array<string, array<string, mixed>>
   */
  private array $definitions = [];

  /**
   * Places of the *.libraries.yml files of the profile, keyed by extension.
   *
   * @var array<string, string>
   */
  private array $profileFiles = [];

  /**
   * Globals provided by a library, keyed by library id.
   *
   * @var array<string, string[]>
   */
  private array $provided = [];

  /**
   * Every library of the profile declares the core libraries its JS uses.
   */
  public function testLibrariesDeclareCoreDependencies(): void {
    $profile = dirname(__DIR__, 5);
    $this->profileFiles = $this->librariesFiles($profile);
    $this->assertNotEmpty($this->profileFiles, 'No *.libraries.yml found in the profile.');
    $this->assertNotEmpty($this->libraries('core'), 'core.libraries.yml not found in the Drupal root.');

    $found = [];
    $checked = 0;
    foreach ($this->profileFiles as $extension => $path) {
      foreach ($this->libraries($extension) as $name => $library) {
        $used = $this->usedGlobals(dirname($path), $library);
        if (!$used) {
          continue;
        }
        $checked++;
        $missing = array_diff($used, $this->dependenciesGlobals($library));
        if ($missing) {
          $dependencies = array_map(static fn (string $global): string => self::GLOBALS[$global], $missing);
          $found[] = substr($path, strlen($profile) + 1) . ' | ' . $name . ' | ' . implode(', ', $dependencies);
        }
      }
    }
    $this->assertGreaterThan(0, $checked, 'No library of the profile uses a core global.');

    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Library whose JS uses a core global without declaring the core library that defines it (broken from Drupal 11.5): add the dependency to the library, or list the case with its ticket in tests/fixtures/library-core-dependencies.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/library-core-dependencies.txt: remove them.');
  }

  /**
   * Returns the *.libraries.yml files of the profile, keyed by extension.
   *
   * @return array<string, string>
   *   Paths of the files.
   */
  private function librariesFiles(string $profile): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $path = $file->getPathname();
      if (str_ends_with($path, '.libraries.yml') && !preg_match('@/(node_modules|tests|vendor)/@', substr($path, strlen($profile)))) {
        $files[basename($path, '.libraries.yml')] = $path;
      }
    }
    ksort($files);
    return $files;
  }

  /**
   * Returns the libraries of an extension, empty when they cannot be read.
   *
   * @return array<string, mixed>
   *   Library definitions keyed by name.
   */
  private function libraries(string $extension): array {
    if (!isset($this->definitions[$extension])) {
      $this->definitions[$extension] = [];
      $path = $this->profileFiles[$extension] ?? $this->extensionLibrariesFile($extension);
      if ($path !== NULL) {
        $data = Yaml::decode(file_get_contents($path)) ?: [];
        $this->definitions[$extension] = array_filter($data, 'is_array');
      }
    }
    return $this->definitions[$extension];
  }

  /**
   * Returns the *.libraries.yml of a core or contrib extension, if found.
   */
  private function extensionLibrariesFile(string $extension): ?string {
    if ($extension === 'core') {
      $candidates = [$this->root . '/core/core.libraries.yml'];
    }
    else {
      $candidates = [];
      foreach (['core/modules', 'core/themes', 'modules/contrib', 'modules', 'themes/contrib'] as $dir) {
        $candidates[] = $this->root . '/' . $dir . '/' . $extension . '/' . $extension . '.libraries.yml';
      }
      // Submodules of a contrib project (jquery_ui_accordion is a project,
      // some modules live in modules/contrib/<project>/modules/<module>).
      $candidates = array_merge($candidates, glob($this->root . '/modules/contrib/*/modules/' . $extension . '/' . $extension . '.libraries.yml') ?: []);
    }
    foreach ($candidates as $candidate) {
      if (is_file($candidate)) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * Returns the globals a library provides, its dependencies followed.
   *
   * @return string[]
   *   Globals of GLOBALS.
   */
  private function providedGlobals(string $id): array {
    if (isset($this->provided[$id])) {
      return $this->provided[$id];
    }
    // Set before the dependencies are followed, against cycles.
    $this->provided[$id] = [];
    [$extension, $name] = explode('/', $id, 2) + [1 => ''];
    $provided = array_merge(array_keys(self::GLOBALS, $id, TRUE), $this->dependenciesGlobals($this->libraries($extension)[$name] ?? []));
    return $this->provided[$id] = array_values(array_unique($provided));
  }

  /**
   * Returns the globals the dependencies of a library provide.
   *
   * @param array $library
   *   Library definition.
   *
   * @return string[]
   *   Globals of GLOBALS.
   */
  private function dependenciesGlobals(array $library): array {
    $provided = [];
    foreach ((array) ($library['dependencies'] ?? []) as $dependency) {
      $provided = array_merge($provided, $this->providedGlobals($dependency));
    }
    return $provided;
  }

  /**
   * Returns the globals the local JS files of a library use.
   *
   * @param string $dir
   *   Directory of the *.libraries.yml file.
   * @param array $library
   *   Library definition.
   *
   * @return string[]
   *   Globals of GLOBALS.
   */
  private function usedGlobals(string $dir, array $library): array {
    $used = [];
    foreach (array_keys(is_array($library['js'] ?? NULL) ? $library['js'] : []) as $js) {
      if (preg_match('@^([a-z][a-z0-9+.-]*:|/)@i', $js) || !is_file($dir . '/' . $js)) {
        continue;
      }
      $used = array_merge($used, $this->globalsOf(file_get_contents($dir . '/' . $js)));
    }
    return array_values(array_unique($used));
  }

  /**
   * Returns the globals a JS text uses, comments left out.
   *
   * @return string[]
   *   Globals of GLOBALS.
   */
  private function globalsOf(string $js): array {
    $js = preg_replace('@/\*.*?\*/@s', '', $js);
    $js = preg_replace('@(^|[^:\\\\\'"])//[^\n]*@', '$1', $js);
    $used = [];
    foreach (['Drupal', 'drupalSettings', 'jQuery'] as $global) {
      if (preg_match('/\b' . $global . '\b/', $js)) {
        $used[] = $global;
      }
    }
    if (!in_array('jQuery', $used, TRUE) && preg_match('/(?<![\w$.])\$\s*[(.]/', $js) && !$this->definesDollar($js)) {
      $used[] = 'jQuery';
    }
    if (preg_match('/(?<![\w$.])once\s*\(/', $js)) {
      $used[] = 'once';
    }
    return $used;
  }

  /**
   * Tells whether a JS text defines its own "$" (variable or parameter).
   */
  private function definesDollar(string $js): bool {
    return (bool) preg_match('/\b(var|let|const)\s+\$\s*=|\bfunction\s*\$\s*\(|[(,]\s*\$\s*([,)]|=>)/', $js);
  }

  /**
   * Returns the known cases, as "<file> | <library> | <dependencies>".
   *
   * @return string[]
   *   The cases.
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/library-core-dependencies.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $parts = array_map('trim', explode('|', $line));
        $known[] = $parts[0] . ' | ' . $parts[1] . ' | ' . $parts[2];
      }
    }
    sort($known);
    return $known;
  }

}
