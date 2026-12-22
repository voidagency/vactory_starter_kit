<?php

namespace Drupal\Tests\vactory_core\Unit;

use Composer\InstalledVersions;
use Drupal\Tests\UnitTestCase;
use PHP_CodeSniffer\Config;
use PHP_CodeSniffer\Files\DummyFile;
use PHP_CodeSniffer\Runner;

/**
 * The "_FRONTEND context" rule of the pre-commit hook (Redmine #73035).
 *
 * The rule asks for the "_FRONTEND" context on t() in code that answers the
 * fronts, as a warning. Strings of the back office are not concerned. The
 * file is checked as the hook checks it (scripts/githooks/pre_commit.sh).
 *
 * @group vactory_core
 */
class TranslationContextSniffTest extends UnitTestCase {

  /**
   * Code with t() calls without the "_FRONTEND" context.
   */
  private const CODE = <<<'PHP'
<?php

function demo() {
  $a = t('Read more');
  $b = t('Hello @name, you have @count items', ['@name' => 'Jane', '@count' => 2]);
  $c = t('Saved', [], ['context' => '_FRONTEND']);
  $d = $this->t('Next');
  return [$a, $b, $c, $d];
}

PHP;

  /**
   * Code that answers the fronts: a warning per t() without the context.
   */
  public function testFrontCodeIsWarned(): void {
    $result = $this->check('modules/vactory_decoupled/src/Controller/DemoController.php');
    $this->assertSame([], $result['errors']);
    $this->assertSame([4, 5, 7], $result['warnings']);
  }

  /**
   * JSON:API plugins of any module answer the fronts.
   */
  public function testJsonApiPluginIsWarned(): void {
    $result = $this->check('modules/vactory_news/src/Plugin/jsonapi/FieldEnhancer/DemoEnhancer.php');
    $this->assertSame([4, 5, 7], $result['warnings']);
  }

  /**
   * Arguments with a comma, in the last call of the file: no crash.
   */
  public function testArgumentsWithCommaLastInFile(): void {
    $code = "<?php\n\n\$b = t('Hello @name, @count', ['@name' => 'Jane', '@count' => 2]);\n";
    $result = $this->check('modules/vactory_decoupled/src/Controller/DemoController.php', $code);
    $this->assertSame(['errors' => [], 'warnings' => [3]], $result);
  }

  /**
   * Back-office code is not concerned.
   */
  public function testBackOfficeCodeIsNotWarned(): void {
    foreach ([
      'modules/vactory_news/src/Controller/DemoController.php',
      'modules/vactory_news/vactory_news.module',
      'modules/vactory_decoupled/src/Form/DemoSettingsForm.php',
    ] as $path) {
      $this->assertSame(['errors' => [], 'warnings' => []], $this->check($path), $path);
    }
  }

  /**
   * Runs the translation standard of the hook on the code, at this path.
   *
   * @return array
   *   Line numbers of the errors and warnings.
   */
  private function check(string $path, string $code = self::CODE): array {
    $phpcs = InstalledVersions::getInstallPath('squizlabs/php_codesniffer');
    require_once $phpcs . '/autoload.php';
    $standard = dirname(__DIR__, 5) . '/scripts/githooks/lint/InterfaceTranslationStandard';
    $runner = new Runner();
    $runner->config = new Config(['dummy'], FALSE);
    $runner->config->standards = [$standard];
    $runner->init();
    $file = new DummyFile($code, $runner->ruleset, $runner->config);
    $file->path = $path;
    $file->process();
    return [
      'errors' => array_keys($file->getErrors()),
      'warnings' => array_keys($file->getWarnings()),
    ];
  }

}
