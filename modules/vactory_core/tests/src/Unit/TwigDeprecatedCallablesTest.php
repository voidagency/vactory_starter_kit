<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Core\Template\TwigTransTokenParser;
use Drupal\Tests\UnitTestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Checks that no template of the profile uses a deprecated Twig callable.
 *
 * Twig deprecates filters, functions and tests before removing them in the
 * next major version: the "spaceless" filter, deprecated in Twig 3.12, is
 * removed in Twig 4, and four templates of the profile still applied it
 * (Redmine #73148). Twig reports such a use when it parses the template, so
 * each template is parsed with the callables of the installed Twig.
 *
 * @group vactory_core
 */
class TwigDeprecatedCallablesTest extends UnitTestCase {

  /**
   * No template of the profile uses a deprecated Twig filter, function, test.
   */
  public function testTemplatesOfTheProfile(): void {
    $profile = dirname(__DIR__, 5);
    $templates = [];
    foreach (new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)), '/\.twig$/') as $file) {
      $templates[substr($file->getPathname(), strlen($profile) + 1)] = file_get_contents($file->getPathname());
    }
    $this->assertNotEmpty($templates);
    $this->assertSame([], self::deprecations($templates), 'Replace the deprecated Twig callable: Twig 4 removes it.');
  }

  /**
   * The check reports a deprecated filter, and only it.
   */
  public function testChecker(): void {
    $this->assertSame([], self::deprecations(['a.twig' => '{% apply upper %}<p> x </p>{% endapply %}{{ x|t|clean_class }}']));
    $found = self::deprecations(['a.twig' => "\n{% apply spaceless %}<p> x </p>{% endapply %}"]);
    $this->assertCount(1, $found);
    $this->assertStringStartsWith('a.twig: ', $found[0]);
    $this->assertStringContainsString('spaceless', $found[0]);
  }

  /**
   * The deprecations Twig reports while parsing the templates.
   *
   * @param string[] $templates
   *   Sources of the templates, keyed by path.
   *
   * @return string[]
   *   "path: message" of each deprecation.
   */
  private static function deprecations(array $templates): array {
    $twig = new Environment(new ArrayLoader());
    // Filters, functions and tests of Drupal and its modules: unknown to Twig,
    // they are not deprecated by it.
    $twig->registerUndefinedFilterCallback(fn ($name) => new TwigFilter($name, fn () => NULL));
    $twig->registerUndefinedFunctionCallback(fn ($name) => new TwigFunction($name, fn () => NULL));
    $twig->registerUndefinedTestCallback(fn ($name) => new TwigTest($name, fn () => NULL));
    $twig->addTokenParser(new TwigTransTokenParser());
    $found = [];
    foreach ($templates as $path => $source) {
      $messages = [];
      // Deprecations of Twig itself, not those of the classes of Drupal.
      set_error_handler(function (int $type, string $message) use (&$messages): bool {
        if (str_starts_with($message, 'Since twig/twig ')) {
          $messages[] = $message;
        }
        return TRUE;
      }, E_USER_DEPRECATED);
      try {
        $twig->parse($twig->tokenize(new Source($source, basename($path), $path)));
      }
      finally {
        restore_error_handler();
      }
      foreach ($messages as $message) {
        $found[] = $path . ': ' . $message;
      }
    }
    return $found;
  }

}
