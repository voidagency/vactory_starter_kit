<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Already minified JS files, as the patch of advagg in the profile leaves them.
 *
 * The module advagg_js_minify does not minify an already minified file. The
 * profile patches it to drop the header comment of such a file (name,
 * version, license). The former patch removed '/[*][!]*(.)*[*]/' on the
 * whole file: it cut from a "/*" inside a string ("image/*" in
 * additional-methods.min.js of jquery-validation) to the last end of comment
 * of the line, and with PCRE JIT it could fail and return an empty file. The
 * minifier service of advagg is run as the aggregation runs it.
 *
 * Redmine #73056.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class AdvaggMinifiedHeaderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'advagg', 'advagg_js_minify'];

  /**
   * Minified code with a comment marker in a string and in a regex.
   */
  private const CODE = 'var a="image/*";var b=/\/\*/g;var c=1;var d=2;var e=3;var f=4;var g=5;var h=6;var i=7;var j=8;var k=9;var l=a.replace(b,"");';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['advagg_js_minify']);
    // The minifier shipped by the profile (JShrink); any minifier but 0 runs
    // the same branch for an already minified file.
    $this->config('advagg_js_minify.settings')->set('minifier', 4)->save();
  }

  /**
   * The header comment goes, the code stays whole.
   */
  public function testHeaderCommentRemovedCodeKept(): void {
    $source = "/*! lib v1.2.3 | MIT */\n" . self::CODE . "\n";
    $this->assertSame(self::CODE . "\n", $this->optimize($source, 'lib.min.js'));
  }

  /**
   * A file without header comment is left as it is.
   */
  public function testFileWithoutHeaderUnchanged(): void {
    $source = self::CODE . "\n";
    $this->assertSame($source, $this->optimize($source, 'lib.min.js'));
  }

  /**
   * The minified file of jquery-validation stays whole and valid.
   */
  public function testJqueryValidationAdditionalMethods(): void {
    $path = $this->jqueryValidationAdditionalMethods();
    if ($path === NULL) {
      $this->markTestSkipped('jquery-validation/additional-methods.min.js is not installed in a libraries directory.');
    }
    $source = file_get_contents(DRUPAL_ROOT . '/' . $path);
    $this->assertStringStartsWith('/*', $source);

    $optimized = $this->optimize($source, $path);

    $this->assertStringStartsNotWith('/*', $optimized);
    $this->assertStringContainsString('image/*', $optimized);
    // Only the header comment and the blank space after it are removed.
    $this->assertStringEndsWith($optimized, $source);
  }

  /**
   * Finds additional-methods.min.js of jquery-validation.
   *
   * Searched as the core finds a library: in the libraries directories of
   * the site, the profile and the root. The file is at the root of the
   * package when copied by hand, in dist/ when installed by composer
   * (npm-asset/jquery-validation, Redmine #72979, #72857).
   *
   * @return string|null
   *   The path from the root, or NULL when the library is not installed.
   */
  private function jqueryValidationAdditionalMethods(): ?string {
    $finder = $this->container->get('library.libraries_directory_file_finder');
    foreach (['jquery-validation/dist/additional-methods.min.js', 'jquery-validation/additional-methods.min.js'] as $file) {
      $path = $finder->find($file);
      if ($path !== FALSE) {
        return $path;
      }
    }
    return NULL;
  }

  /**
   * Runs the JS minifier service of advagg on a file.
   */
  private function optimize(string $source, string $path): string {
    $optimized = $this->container->get('advagg.js_minifier')->optimize($source, ['data' => $path, 'type' => 'file'], []);
    $this->assertIsString($optimized);
    $this->assertNotSame('', $optimized, 'The file is not emptied.');
    $this->assertNodeSyntax($optimized);
    return $optimized;
  }

  /**
   * Checks the syntax with node when it is installed.
   */
  private function assertNodeSyntax(string $js): void {
    exec('command -v node', $output, $code);
    if ($code !== 0) {
      return;
    }
    $base = tempnam(sys_get_temp_dir(), 'advagg');
    $file = $base . '.js';
    file_put_contents($file, $js);
    exec('node --check ' . escapeshellarg($file) . ' 2>&1', $errors, $code);
    unlink($file);
    unlink($base);
    $this->assertSame(0, $code, implode("\n", $errors));
  }

}
