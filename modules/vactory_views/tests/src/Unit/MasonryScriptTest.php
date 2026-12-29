<?php

namespace Drupal\Tests\vactory_views\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The masonry script runs without the masonry plugin.
 *
 * The library vactory_views/masonry (style "Masonry" of a view) calls
 * $.fn.masonry, which the front theme provides, not the library. Since the
 * library reaches the page (Redmine #73204), a theme without the plugin got
 * "$grid.masonry is not a function".
 *
 * The script runs in Node (tests/fixtures/masonry-harness.js), on a page with
 * one ".vactory-masonry" element, through the behaviors of the core drupal.js;
 * jQuery is a stub.
 *
 * @group vactory_views
 */
class MasonryScriptTest extends UnitTestCase {

  /**
   * Settings as template_preprocess_vactory_views_masonry() renders them.
   */
  private const SETTINGS = [
    'transitionDuration' => '0.4s',
    'stagger' => 30,
    'resize' => TRUE,
    'horizontalOrder' => TRUE,
    'originTop' => TRUE,
  ];

  /**
   * Without the masonry plugin, the behavior does nothing and throws nothing.
   */
  public function testWithoutPluginNoError(): void {
    $result = $this->runMasonry(['settings' => json_encode(self::SETTINGS)]);
    $this->assertSame([], $result['errors']);
    $this->assertSame([], $result['masonry']);
  }

  /**
   * With the plugin, it gets the view settings merged with the defaults.
   *
   * Characterization: the same settings as before Redmine #73204.
   */
  public function testWithPluginSettingsMerged(): void {
    $result = $this->runMasonry([
      'masonry' => TRUE,
      'settings' => json_encode(self::SETTINGS),
    ]);
    $this->assertSame([], $result['errors']);
    $this->assertSame([['itemSelector' => '.mansory-grid-item'] + self::SETTINGS], $result['masonry']);
  }

  /**
   * Settings absent or invalid: the plugin starts with the defaults.
   */
  public function testWithPluginBadSettingsDefaults(): void {
    foreach ([[], ['settings' => '{bad']] as $scenario) {
      $result = $this->runMasonry(['masonry' => TRUE] + $scenario);
      $this->assertSame([], $result['errors']);
      $this->assertSame([['itemSelector' => '.mansory-grid-item']], $result['masonry']);
    }
  }

  /**
   * Runs masonry.js in the harness and returns its result.
   *
   * @param array<string, mixed> $scenario
   *   What the page provides (see tests/fixtures/masonry-harness.js).
   *
   * @return array{errors: string[], masonry: array<int, array<string, mixed>>}
   *   Errors thrown, and the settings of each call to the plugin.
   */
  private function runMasonry(array $scenario): array {
    $node = (new ExecutableFinder())->find('node');
    if ($node === NULL) {
      // The CI image (vactory-ci) has Node: the test must not skip there.
      if (getenv('CI')) {
        $this->fail('Node is not installed.');
      }
      $this->markTestSkipped('Node is not installed.');
    }
    $module = dirname(__DIR__, 3);
    $process = new Process([
      $node,
      $module . '/tests/fixtures/masonry-harness.js',
      $this->root . '/core/misc/drupal.js',
      $module . '/assets/js/masonry.js',
      json_encode((object) $scenario, JSON_THROW_ON_ERROR),
    ]);
    $process->mustRun();
    return json_decode($process->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
