<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Checks that the Kernel and Functional tests run in separate processes.
 *
 * Drupal 11.3 deprecates a Kernel, Functional or FunctionalJavascript test
 * class without the #[RunTestsInSeparateProcesses] attribute; Drupal 12
 * throws an exception (Redmine #73040). The check reads the test classes of
 * the folders Drupal runs as such suites, and the test classes elsewhere that
 * extend a Kernel or browser test base class of the core.
 *
 * @group vactory_core
 */
class SeparateProcessesAttributeTest extends UnitTestCase {

  /**
   * Every Kernel and Functional test class of the profile has the attribute.
   */
  public function testTestClassesHaveTheAttribute(): void {
    $profile = dirname(__DIR__, 5);
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '#/tests/.*Test\.php$#'
    );
    $missing = [];
    $checked = 0;
    foreach ($files as $file) {
      $source = file_get_contents($file->getPathname());
      if (!self::isCoreSuiteTest($file->getPathname(), $source)) {
        continue;
      }
      $checked++;
      if (!self::hasAttribute($source)) {
        $missing[] = substr($file->getPathname(), strlen($profile) + 1);
      }
    }
    sort($missing);
    $this->assertGreaterThan(100, $checked);
    $this->assertSame([], $missing, 'Add #[RunTestsInSeparateProcesses] (PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses) to the test class.');
  }

  /**
   * The checker requires the attribute on concrete classes only.
   */
  #[DataProvider('sources')]
  public function testChecker(string $source, bool $expected): void {
    $this->assertSame($expected, self::hasAttribute($source));
  }

  /**
   * Test class sources and whether they pass.
   */
  public static function sources(): array {
    return [
      'attribute' => ["<?php\n#[RunTestsInSeparateProcesses]\nclass ATest extends KernelTestBase {}", TRUE],
      'attribute among others' => [
        "<?php\n#[RunTestsInSeparateProcesses]\n#[Group('x')]\nfinal class ATest extends KernelTestBase {}",
        TRUE,
      ],
      'no attribute' => ["<?php\n/**\n * Doc.\n */\nclass ATest extends KernelTestBase {}", FALSE],
      'attribute in a comment only' => [
        "<?php\n// #[RunTestsInSeparateProcesses]\nclass ATest extends KernelTestBase {}",
        FALSE,
      ],
      'abstract base' => ["<?php\nabstract class ABase extends KernelTestBase {}", TRUE],
    ];
  }

  /**
   * Whether a test runs as a Kernel, Functional or FunctionalJavascript test.
   *
   * By its folder, or, elsewhere (tests/Functional holds ExistingSite tests),
   * by the base class of the core it extends.
   */
  private static function isCoreSuiteTest(string $path, string $source): bool {
    return preg_match('#/tests/src/(Kernel|Functional|FunctionalJavascript)/#', $path)
      || preg_match('/^(final )?class \w+ extends [\w\\\\]*?\b(\w*KernelTestBase|BrowserTestBase|WebDriverTestBase)\b/m', $source);
  }

  /**
   * Whether the test class of a file has the attribute, or is abstract.
   */
  private static function hasAttribute(string $source): bool {
    if (preg_match('/^abstract class /m', $source)) {
      return TRUE;
    }
    return (bool) preg_match('/^#\[(\\\\?PHPUnit\\\\Framework\\\\Attributes\\\\)?RunTestsInSeparateProcesses\]\n(#\[[^\n]*\]\n)*(final )?class /m', $source);
  }

}
