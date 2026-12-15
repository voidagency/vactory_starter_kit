<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks that the templates of the profile never need the vactory theme.
 *
 * The "twigComponents" Twig namespace is declared by the vactory theme of the
 * projects, not by the profile. A template of the profile that includes,
 * embeds or extends "@twigComponents/…" alone answers 500 under any other
 * theme (vactory_lite, stark, a theme of a project). It passes a list
 * instead, whose last template is shipped by the profile (the module itself,
 * or the shared card of vactory_core): Twig takes the first template it finds
 * (Redmine #72456, #72462).
 *
 * @group vactory_core
 */
class TwigComponentsFallbackTest extends UnitTestCase {

  /**
   * Every @twigComponents template of the profile has a fallback.
   */
  public function testTwigComponentsHaveFallback(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    foreach (self::moduleFiles($profile, '/\.twig$/') as $file) {
      $path = substr($file->getPathname(), strlen($profile) + 1);
      foreach (self::linesWithoutFallback(file_get_contents($file->getPathname())) as $line) {
        $found[] = "$path:$line";
      }
    }
    sort($found);
    $this->assertSame([], $found, 'Pass a list to Twig, ending with a template of the profile: ["@twigComponents/…", "@vactory_core/components/article.twig"].');
  }

  /**
   * Every fallback named after a @twigComponents template exists.
   *
   * The fallback may belong to another module of the profile (the shared card
   * of vactory_core): it is looked up in the templates folder of that module.
   */
  public function testFallbacksExist(): void {
    $profile = dirname(__DIR__, 5);
    $modules = [];
    foreach (self::moduleFiles($profile, '/\.info\.yml$/') as $info) {
      $modules[basename($info->getPathname(), '.info.yml')] = $info->getPath();
    }
    $missing = [];
    $checked = 0;
    foreach (self::moduleFiles($profile, '/\.twig$/') as $file) {
      preg_match_all('/"@twigComponents\/[^"]+",\s*"@(\w+)\/([^"]+)"/', file_get_contents($file->getPathname()), $fallbacks, PREG_SET_ORDER);
      foreach ($fallbacks as [, $module, $template]) {
        $checked++;
        if (!is_file(($modules[$module] ?? '') . '/templates/' . $template)) {
          $missing[] = substr($file->getPathname(), strlen($profile) + 1) . ": @$module/$template";
        }
      }
    }
    $this->assertGreaterThan(0, $checked);
    $this->assertSame([], $missing, 'Fallback templates not found.');
  }

  /**
   * The checker accepts a list with a fallback, and nothing else.
   *
   * @dataProvider templates
   */
  public function testChecker(string $template, array $expected): void {
    $this->assertSame($expected, self::linesWithoutFallback($template));
  }

  /**
   * Templates and the lines the checker reports.
   */
  public static function templates(): array {
    return [
      'embed alone' => [
        '{% embed "@twigComponents/a.twig" %}{% endembed %}',
        [1],
      ],
      'include alone' => [
        "\n{% include '@twigComponents/a.twig' %}",
        [2],
      ],
      'extends alone' => [
        '{% extends "@twigComponents/a.twig" %}',
        [1],
      ],
      'function' => [
        '{{ include("@twigComponents/a.twig") }}',
        [1],
      ],
      'list without fallback' => [
        '{% embed ["@twigComponents/a.twig", "@twigComponents/b.twig"] %}',
        [1],
      ],
      'fallback first' => [
        '{% include ["@my_module/a.twig", "@twigComponents/a.twig"] %}',
        [1],
      ],
      'list with fallback' => [
        '{% embed ["@twigComponents/a.twig", "@my_module/a.twig"] %}',
        [],
      ],
      'function with fallback' => [
        '{{ include(["@twigComponents/a.twig", "@my_module/a.twig"]) }}',
        [],
      ],
      'comment' => [
        "{#\n * Embeds @twigComponents/a.twig.\n #}",
        [],
      ],
      'no component' => [
        '{% include "@my_module/a.twig" %}',
        [],
      ],
    ];
  }

  /**
   * Files of the modules of the profile whose name matches a pattern.
   *
   * @param string $profile
   *   The root of the profile.
   * @param string $pattern
   *   A regular expression.
   *
   * @return \SplFileInfo[]
   *   The files.
   */
  private static function moduleFiles(string $profile, string $pattern): iterable {
    return new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      $pattern
    );
  }

  /**
   * Lines of a template that name @twigComponents without a fallback.
   *
   * @param string $template
   *   The source of the template.
   *
   * @return int[]
   *   The line numbers.
   */
  private static function linesWithoutFallback(string $template): array {
    // Comments, kept line for line.
    $template = preg_replace_callback('/\{#.*?#\}/s', fn ($m) => str_repeat("\n", substr_count($m[0], "\n")), $template);
    // Lists whose last template is not a component: allowed.
    $template = preg_replace_callback('/\[[^\[\]]*\]/', function ($m) {
      preg_match_all('/"([^"]*)"|\'([^\']*)\'/', $m[0], $items);
      $last = end($items[0]);
      if ($last !== FALSE && !str_contains($last, '@twigComponents/')) {
        return str_replace('@twigComponents/', '', $m[0]);
      }
      return $m[0];
    }, $template);
    $lines = [];
    $offset = 0;
    while (($position = strpos($template, '@twigComponents/', $offset)) !== FALSE) {
      $lines[] = substr_count($template, "\n", 0, $position) + 1;
      $offset = $position + 1;
    }
    return array_values(array_unique($lines));
  }

}
