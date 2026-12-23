<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * JS minifier of advagg shipped by the profile, and update 10404.
 *
 * The profile shipped advagg_js_minify with JSqueeze (minifier 5). JSqueeze
 * breaks the modern JS of core/misc/drupal.js: the destructuring
 * "let { protocol } = window.location;" becomes "let{protocol};=...", which
 * throws "Missing initializer in destructuring declaration", and every
 * aggregated script stops. JShrink (minifier 4) keeps it. The minifier
 * service of advagg is run on the file of core, as the aggregation runs it.
 *
 * Redmine #73056.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class AdvaggJsMinifierTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'advagg', 'advagg_js_minify'];

  /**
   * Pieces of drupal.js that a correct minifier keeps as they are.
   */
  private const KEPT = [
    'let{protocol}=window.location;',
    '`${baseUrl}/`',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['advagg_js_minify']);
    require_once $this->profilePath() . '/vactory_starter_kit.install';
  }

  /**
   * With the minifier shipped by the profile, drupal.js stays valid.
   */
  public function testShippedMinifierKeepsDrupalJsValid(): void {
    $shipped = Yaml::decode(file_get_contents($this->profilePath() . '/config/install/advagg_js_minify.settings.yml'));
    $minified = $this->minifyDrupalJs($shipped['minifier']);
    foreach (self::KEPT as $piece) {
      $this->assertStringContainsString($piece, $minified);
    }
    $this->assertNodeSyntax($minified, TRUE);
    $this->assertSame(4, $shipped['minifier'], 'The profile ships JShrink.');
  }

  /**
   * JSqueeze breaks drupal.js: the reason why the profile leaves it.
   */
  public function testJsqueezeBreaksDrupalJs(): void {
    $minified = $this->minifyDrupalJs(5);
    $this->assertStringContainsString('let{protocol};=window.location;', $minified);
    $this->assertStringNotContainsString('`${baseUrl}/`', $minified);
    $this->assertNodeSyntax($minified, FALSE);
  }

  /**
   * Update 10404 moves JSqueeze to JShrink and keeps any other choice.
   *
   * @dataProvider updateCases
   */
  public function testUpdate10404(int $before, int $after, string $message): void {
    $this->config('advagg_js_minify.settings')->set('minifier', $before)->save();

    $this->assertSame($message, (string) vactory_starter_kit_update_10404());
    $this->assertSame($after, $this->config('advagg_js_minify.settings')->get('minifier'));

    // Run again: nothing changes.
    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10404());
    $this->assertSame($after, $this->config('advagg_js_minify.settings')->get('minifier'));
  }

  /**
   * Minifier before the update, after it, message of the update.
   */
  public static function updateCases(): array {
    $done = 'advagg_js_minify: JS minifier set to JShrink instead of JSqueeze, which broke the aggregated JS.';
    return [
      'JSqueeze' => [5, 4, $done],
      'JShrink' => [4, 4, 'Nothing to do.'],
      'JSMin+' => [1, 1, 'Nothing to do.'],
      'disabled' => [0, 0, 'Nothing to do.'],
    ];
  }

  /**
   * Without advagg_js_minify (no settings), the update does nothing.
   */
  public function testUpdate10404WithoutAdvaggJsMinify(): void {
    $this->config('advagg_js_minify.settings')->delete();
    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10404());
    $this->assertTrue($this->config('advagg_js_minify.settings')->isNew());
  }

  /**
   * Minifies core/misc/drupal.js with the minifier service of advagg.
   */
  private function minifyDrupalJs(int $minifier): string {
    $this->config('advagg_js_minify.settings')->set('minifier', $minifier)->save();
    $path = 'core/misc/drupal.js';
    $source = file_get_contents(DRUPAL_ROOT . '/' . $path);
    $minified = $this->container->get('advagg.js_minifier')->optimize($source, ['data' => $path, 'type' => 'file'], []);
    $this->assertLessThan(strlen($source), strlen($minified), 'drupal.js was minified.');
    return $minified;
  }

  /**
   * Checks the syntax with node when it is installed.
   */
  private function assertNodeSyntax(string $js, bool $valid): void {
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
    $this->assertSame($valid, $code === 0, implode("\n", $errors));
  }

  /**
   * Path of the profile.
   */
  private function profilePath(): string {
    return dirname(__DIR__, 5);
  }

}
