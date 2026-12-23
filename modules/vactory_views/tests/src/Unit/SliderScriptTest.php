<?php

namespace Drupal\Tests\vactory_views\Unit;

use Drupal\Tests\UnitTestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * The slider script runs without the vactory theme.
 *
 * The library vactory_views/slider (style "Slider" of a view) uses Slick,
 * Drupal.vars.vactory and Drupal.theme.vButtonMarkup, which the vactory theme
 * provides, not the library. Under another front theme, the behavior threw
 * "Cannot read properties of undefined (reading 'vactory')" or
 * "$slider.slick is not a function" (Redmine #73207).
 *
 * The script runs in Node (tests/fixtures/slider-harness.js), on a page with
 * one slider of four items, through the behaviors of the core drupal.js;
 * jQuery is a stub.
 *
 * @group vactory_views
 */
class SliderScriptTest extends UnitTestCase {

  /**
   * Without Slick nor the theme, the behavior does nothing and throws nothing.
   */
  public function testWithoutSlickNorThemeNoError(): void {
    $result = $this->runSlider([]);
    $this->assertSame([], $result['errors']);
    $this->assertSame([], $result['slick']);
  }

  /**
   * Theme variables without Slick: no "$slider.slick is not a function".
   */
  public function testThemeWithoutSlickNoError(): void {
    $result = $this->runSlider(['vars' => ['is_rtl' => FALSE], 'button' => TRUE]);
    $this->assertSame([], $result['errors']);
    $this->assertSame([], $result['slick']);
  }

  /**
   * Slick without the theme: the slider starts, with plain arrow buttons.
   */
  public function testSlickWithoutThemeStartsSlider(): void {
    $result = $this->runSlider(['slick' => TRUE]);
    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['slick']);
    $this->assertFalse($result['slick'][0]['rtl']);
    $this->assertSame('<button type="button" class="slick-prev" aria-label="previous-slide"></button>', $result['slick'][0]['prevArrow']);
    $this->assertSame('<button type="button" class="slick-next" aria-label="next-slide"></button>', $result['slick'][0]['nextArrow']);
  }

  /**
   * Slick without the theme, on a right-to-left page: Slick in RTL mode.
   */
  public function testSlickWithoutThemeReadsPageDirection(): void {
    $result = $this->runSlider(['slick' => TRUE, 'rtl' => TRUE]);
    $this->assertSame([], $result['errors']);
    $this->assertTrue($result['slick'][0]['rtl']);
    $this->assertSame('<button type="button" class="slick-next" aria-label="next-slide"></button>', $result['slick'][0]['prevArrow']);
  }

  /**
   * With the vactory theme, Slick gets the same settings as before the fix.
   *
   * Characterization: the expected settings are the output of the script
   * before Redmine #73207 (theme variables in RTL, vButtonMarkup, Slick).
   */
  public function testWithThemeSettingsUnchanged(): void {
    $result = $this->runSlider([
      'vars' => ['is_rtl' => TRUE],
      'button' => TRUE,
      'slick' => TRUE,
      'rtl' => TRUE,
    ]);
    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['slick']);
    $settings = $result['slick'][0];
    unset($settings['appendDots']);
    $this->assertSame([
      'rtl' => TRUE,
      'dots' => TRUE,
      'arrows' => TRUE,
      'infinite' => TRUE,
      'slidesToShow' => 3,
      'slidesToScroll' => 3,
      'cssEase' => 'cubic-bezier(0.585, -0.005, 0.635, 0.920)',
      'useTransform' => TRUE,
      'accessibility' => FALSE,
      'speed' => 800,
      'responsive' => [
        ['breakpoint' => 992, 'settings' => ['slidesToShow' => 2]],
        [
          'breakpoint' => 768,
          'settings' => [
            'arrows' => FALSE,
            'dots' => TRUE,
            'slidesToShow' => 1,
            'slidesToScroll' => 1,
            'centerMode' => FALSE,
            'centerPadding' => '30px',
          ],
        ],
      ],
      'nextArrow' => '<button type="button" class="slick-prev" aria-label="previous-slide"><i class="icon-arrow-left"></i></button>',
      'prevArrow' => '<button type="button" class="slick-next" aria-label="next-slide"><i class="icon-arrow-right"></i></button>',
    ], $settings);
  }

  /**
   * Runs slider.js in the harness and returns its result.
   *
   * @param array<string, mixed> $scenario
   *   What the front theme provides (see tests/fixtures/slider-harness.js).
   *
   * @return array{errors: string[], slick: array<int, array<string, mixed>>}
   *   Errors thrown, and the settings of each call to Slick.
   */
  private function runSlider(array $scenario): array {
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
      $module . '/tests/fixtures/slider-harness.js',
      $this->root . '/core/misc/drupal.js',
      $module . '/assets/js/slider.js',
      json_encode((object) $scenario, JSON_THROW_ON_ERROR),
    ]);
    $process->mustRun();
    return json_decode($process->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
