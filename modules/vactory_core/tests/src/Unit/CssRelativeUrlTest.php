<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Every relative url() of the CSS files of the profile names an existing file.
 *
 * The browser resolves a relative url() against the CSS file (Drupal keeps
 * that target when it aggregates the file): a missing target is a 404 on
 * every page that loads the CSS (Redmine #72726).
 *
 * The url() is resolved from the place of the profile in the Drupal root
 * (profiles/contrib/vactory_starter_kit when installed by Composer), so a
 * url() that leaves the profile, towards the core for instance, is checked
 * against the files of the site.
 *
 * Not checked: data: URIs, URLs with a scheme (https:, …) or protocol-relative
 * (//…), fragments (#…), and absolute paths (/…): an absolute path depends on
 * the base path of the site and may name a file of the project, not of the
 * profile. Neither are the CSS files of third-party libraries copied as
 * published (THIRD_PARTY), nor tests, vendor and node_modules.
 *
 * An absolute url() towards /themes/… in a CSS or SCSS file of the profile is
 * refused, unless it names a file shipped by the profile at that path: it
 * names the theme of one project, a 404 on every other site (Redmine #72860).
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/css-missing-url-targets.txt.
 *
 * @group vactory_core
 */
class CssRelativeUrlTest extends UnitTestCase {

  /**
   * Places of the profile in the Drupal root, first one found wins.
   */
  private const PROFILE_PLACES = [
    'profiles/contrib/vactory_starter_kit',
    'profiles/vactory_starter_kit',
    'profiles/custom/vactory_starter_kit',
  ];

  /**
   * Third-party libraries copied as published, relative to the profile.
   *
   * Directory => why it is not checked.
   */
  private const THIRD_PARTY = [
    // alexis.css names arrows_strip_up.png, arrows_strip_down.png and
    // grid_handle_bottom.png, which the upstream package does not ship either.
    'modules/vactory_dynamic_field/modules/vactory_dynamic_field_unitegallery/js/library/unitegallery' => 'Unite Gallery, as published upstream',
  ];

  /**
   * Every relative url() of the profile CSS names an existing file.
   */
  public function testRelativeUrlTargetsExist(): void {
    $profile = dirname(__DIR__, 5);
    $place = $this->profilePlace();

    $found = [];
    $checked = 0;
    foreach ($this->cssFiles($profile) as $relative) {
      $css = file_get_contents($profile . '/' . $relative);
      foreach ($this->relativeUrls($css) as $url) {
        $checked++;
        $target = $this->normalize(dirname($place . '/' . $relative) . '/' . preg_replace('@[?#].*$@', '', $url));
        if (!file_exists($this->root . '/' . $target)) {
          $found[] = $relative . ' | ' . $url;
        }
      }
    }
    $this->assertGreaterThan(0, $checked, 'No relative url() found in the CSS files of the profile.');

    $found = array_values(array_unique($found));
    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Relative url() of a CSS file that names a missing file (404): fix the path, remove the rule, add the file, or list the case with its ticket in tests/fixtures/css-missing-url-targets.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/css-missing-url-targets.txt: remove them.');
  }

  /**
   * No CSS or SCSS file of the profile names the theme of a project.
   */
  public function testNoAbsoluteUrlToProjectTheme(): void {
    $profile = dirname(__DIR__, 5);

    $found = [];
    foreach ($this->cssFiles($profile, ['.css', '.scss']) as $relative) {
      foreach ($this->urls(file_get_contents($profile . '/' . $relative)) as $url) {
        $path = preg_replace('@[?#].*$@', '', $url);
        if (str_starts_with($path, '/themes/') && !file_exists($profile . $path)) {
          $found[] = $relative . ' | ' . $url;
        }
      }
    }
    $this->assertSame([], array_values(array_unique($found)), 'Absolute url() towards /themes/… in a CSS or SCSS file of the profile: it names the theme of a project, a 404 on every other site. Use a file shipped by the profile, with a relative url(), or remove the rule.');
  }

  /**
   * Returns the place of the profile, relative to the Drupal root.
   */
  private function profilePlace(): string {
    foreach (self::PROFILE_PLACES as $place) {
      if (is_file($this->root . '/' . $place . '/vactory_starter_kit.info.yml')) {
        return $place;
      }
    }
    $this->fail('The profile is not found in the Drupal root (' . implode(', ', self::PROFILE_PLACES) . ').');
  }

  /**
   * Returns the CSS files of the profile, relative to the profile, sorted.
   *
   * @param string $profile
   *   The directory of the profile.
   * @param string[] $extensions
   *   The extensions of the files, dot included.
   *
   * @return string[]
   *   Paths of the files.
   */
  private function cssFiles(string $profile, array $extensions = ['.css']): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $relative = substr($file->getPathname(), strlen($profile) + 1);
      if ($this->hasExtension($relative, $extensions) && !preg_match('@(^|/)(node_modules|tests|vendor)/@', $relative) && !$this->isThirdParty($relative)) {
        $files[] = $relative;
      }
    }
    sort($files);
    return $files;
  }

  /**
   * Tells whether a path ends with one of the extensions.
   *
   * @param string $path
   *   The path.
   * @param string[] $extensions
   *   The extensions, dot included.
   */
  private function hasExtension(string $path, array $extensions): bool {
    foreach ($extensions as $extension) {
      if (str_ends_with($path, $extension)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Tells whether a file belongs to a third-party library of THIRD_PARTY.
   */
  private function isThirdParty(string $relative): bool {
    foreach (array_keys(self::THIRD_PARTY) as $dir) {
      if (str_starts_with($relative, $dir . '/')) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns the relative url() values of a CSS text, comments left out.
   *
   * @return string[]
   *   The values, unquoted.
   */
  private function relativeUrls(string $css): array {
    $urls = [];
    foreach ($this->urls($css) as $url) {
      if (!preg_match('@^([a-z][a-z0-9+.-]*:|/|#)@i', $url)) {
        $urls[] = $url;
      }
    }
    return $urls;
  }

  /**
   * Returns the url() values of a CSS text, comments left out.
   *
   * @return string[]
   *   The values, unquoted and not empty.
   */
  private function urls(string $css): array {
    $css = preg_replace('@/\*.*?\*/@s', '', $css);
    preg_match_all('@url\(\s*([\'"]?)(.*?)\1\s*\)@i', $css, $matches);
    return array_values(array_filter(array_map('trim', $matches[2]), static fn (string $url): bool => $url !== ''));
  }

  /**
   * Removes the "." and ".." segments of a relative path.
   */
  private function normalize(string $path): string {
    $segments = [];
    foreach (explode('/', $path) as $segment) {
      if ($segment === '..') {
        array_pop($segments);
      }
      elseif ($segment !== '.' && $segment !== '') {
        $segments[] = $segment;
      }
    }
    return implode('/', $segments);
  }

  /**
   * Returns the known cases, as "<CSS file relative to the profile> | <url>".
   *
   * @return string[]
   *   The cases.
   */
  private function knownCases(): array {
    $lines = file(dirname(__DIR__, 2) . '/fixtures/css-missing-url-targets.txt', FILE_IGNORE_NEW_LINES);
    $known = [];
    foreach ($lines as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $parts = array_map('trim', explode('|', $line));
        $known[] = $parts[0] . ' | ' . $parts[1];
      }
    }
    sort($known);
    return $known;
  }

}
