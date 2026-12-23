<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Core\Template\TwigTransTokenParser;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Node\Expression\ConstantExpression;
use Twig\Node\Expression\MacroReferenceExpression;
use Twig\Node\ImportNode;
use Twig\Node\MacroNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Checks that the templates of the profile call their macros as Twig 4 will.
 *
 * Twig 3.29 deprecates a macro call that leaves out an argument without
 * default value, passes more arguments than the macro declares, or names the
 * macro with another case; Twig 4 refuses them. The header templates called
 * their menu macros without the "level" argument (Redmine #73054).
 *
 * The check reads the syntax tree of each template: calls through "_self" and
 * through "import" of a template of the same module are checked.
 *
 * @group vactory_core
 */
class TwigMacroCallsTest extends UnitTestCase {

  /**
   * Every macro call of the profile passes the arguments its macro needs.
   */
  public function testMacroCallsOfTheProfile(): void {
    $profile = dirname(__DIR__, 5);
    $templates = [];
    foreach (new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)), '/\.twig$/') as $file) {
      $templates[$file->getPathname()] = file_get_contents($file->getPathname());
    }
    $found = [];
    $checked = 0;
    foreach (self::wrongCalls($templates, $checked) as $call) {
      $found[] = substr($call, strlen($profile) + 1);
    }
    sort($found);
    $this->assertGreaterThan(0, $checked);
    $this->assertSame([], $found, 'Pass every argument without default value, or give it a default value in the macro definition.');
  }

  /**
   * The checker reports the calls Twig 4 refuses, and only them.
   */
  #[DataProvider('templates')]
  public function testChecker(array $templates, array $expected): void {
    $checked = 0;
    $this->assertSame($expected, self::wrongCalls($templates, $checked));
  }

  /**
   * Templates and the calls the checker reports.
   */
  public static function templates(): array {
    $menu = '{% macro menu(items, level) %}{{ level }}{% endmacro %}';
    $optional = '{% macro menu(items, level = null) %}{{ level }}{% endmacro %}';
    return [
      'all arguments' => [['/m/a.twig' => $menu . '{{ _self.menu(x, 1) }}'], []],
      'missing argument' => [['/m/a.twig' => $menu . '{{ _self.menu(x) }}'], ['/m/a.twig:1 menu']],
      'named argument' => [['/m/a.twig' => $menu . '{{ _self.menu(x, level = 1) }}'], []],
      'default value' => [['/m/a.twig' => $optional . '{{ _self.menu(x) }}'], []],
      'extra argument' => [['/m/a.twig' => $menu . '{{ _self.menu(x, 1, 2) }}'], ['/m/a.twig:1 menu']],
      'other case' => [['/m/a.twig' => $menu . '{{ _self.Menu(x, 1) }}'], ['/m/a.twig:1 Menu']],
      'imported, missing argument' => [
        [
          '/m/macros.twig' => $menu,
          '/m/b.twig' => "{% import \"macros.twig\" as m %}\n{{ m.menu(x) }}",
        ],
        ['/m/b.twig:2 menu'],
      ],
      'imported, all arguments' => [
        [
          '/m/macros.twig' => $menu,
          '/m/b.twig' => '{% import "macros.twig" as m %}{{ m.menu(x, 1) }}',
        ],
        [],
      ],
      'imported from elsewhere' => [['/m/b.twig' => '{% import "@other/x.twig" as m %}{{ m.menu(x) }}'], []],
    ];
  }

  /**
   * Macro calls that leave out, add or misname an argument.
   *
   * @param string[] $templates
   *   Sources of the templates, keyed by path.
   * @param int $checked
   *   Receives the number of calls checked.
   *
   * @return string[]
   *   "path:line name" of each wrong call.
   */
  private static function wrongCalls(array $templates, int &$checked): array {
    $twig = self::twig();
    $modules = [];
    foreach ($templates as $path => $source) {
      $modules[$path] = $twig->parse($twig->tokenize(new Source($source, basename($path), $path)));
    }
    $wrong = [];
    foreach ($modules as $path => $module) {
      $imports = ['_self' => self::macros($module)];
      foreach (self::nodes($module, ImportNode::class) as $import) {
        $expr = $import->getNode('expr');
        $target = dirname($path) . '/' . ($expr instanceof ConstantExpression ? $expr->getAttribute('value') : '');
        if (isset($modules[$target])) {
          $imports[$import->getNode('var')->getNode('var')->getAttribute('name')] = self::macros($modules[$target]);
        }
      }
      foreach (self::nodes($module, MacroReferenceExpression::class) as $call) {
        $macros = $imports[$call->getNode('template')->getAttribute('name')] ?? NULL;
        $name = preg_replace('/^macro_/', '', (string) $call->getAttribute('name'));
        if ($macros === NULL) {
          continue;
        }
        $checked++;
        if (!isset($macros[$name]) || !self::argumentsFit($macros[$name], $call->getNode('arguments'))) {
          $wrong[] = $path . ':' . $call->getTemplateLine() . ' ' . $name;
        }
      }
    }
    return $wrong;
  }

  /**
   * Whether the arguments of a call fit a macro.
   *
   * @param bool[] $signature
   *   Whether each argument is required, keyed by name, in order.
   * @param \Twig\Node\Node $arguments
   *   The arguments of the call.
   */
  private static function argumentsFit(array $signature, Node $arguments): bool {
    $positional = 0;
    $named = [];
    foreach ($arguments->getKeyValuePairs() as $pair) {
      // Positional keys are numbered variables, named keys constants.
      $key = $pair['key']->getAttribute($pair['key']->hasAttribute('value') ? 'value' : 'name');
      is_int($key) ? $positional++ : $named[$key] = TRUE;
    }
    if ($positional > count($signature) || array_diff_key($named, $signature)) {
      return FALSE;
    }
    foreach (array_keys($signature) as $index => $argument) {
      if ($signature[$argument] && $index >= $positional && !isset($named[$argument])) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * The macros of a template: whether each argument is required, by name.
   */
  private static function macros(ModuleNode $module): array {
    $macros = [];
    foreach ($module->getNode('macros') as $name => $macro) {
      assert($macro instanceof MacroNode);
      $macros[$name] = [];
      foreach ($macro->getNode('arguments')->getKeyValuePairs() as $pair) {
        $default = $pair['value'];
        $macros[$name][$pair['key']->getAttribute('name')] = $default->hasAttribute('is_implicit') && $default->getAttribute('is_implicit');
      }
    }
    return $macros;
  }

  /**
   * The nodes of a class in a tree.
   */
  private static function nodes(Node $node, string $class): \Generator {
    if ($node instanceof $class) {
      yield $node;
    }
    foreach ($node as $child) {
      yield from self::nodes($child, $class);
    }
  }

  /**
   * A Twig environment that parses any filter, function and test.
   */
  private static function twig(): Environment {
    $twig = new Environment(new ArrayLoader());
    $twig->registerUndefinedFilterCallback(fn ($name) => new TwigFilter($name, fn () => NULL));
    $twig->registerUndefinedFunctionCallback(fn ($name) => new TwigFunction($name, fn () => NULL));
    $twig->registerUndefinedTestCallback(fn ($name) => new TwigTest($name, fn () => NULL));
    $twig->addTokenParser(new TwigTransTokenParser());
    return $twig;
  }

}
