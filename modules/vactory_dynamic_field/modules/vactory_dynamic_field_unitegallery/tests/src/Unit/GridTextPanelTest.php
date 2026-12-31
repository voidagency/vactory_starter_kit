<?php

namespace Drupal\Tests\vactory_dynamic_field_unitegallery\Unit;

use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

/**
 * The grid gallery text panel follows the disableText setting (Redmine #73250).
 *
 * The template wrote data-disabletext with an inverted sense and a misspelled
 * extra_fields key, and the script read data('disableText'), which looks for
 * data-disable-text: slider_enable_text_panel never received the setting.
 *
 * The template is rendered with Twig, its data attributes are given to
 * js/variants/grid.js in Node (tests/fixtures/grid-harness.js), through the
 * behaviors of the core drupal.js; jQuery is a stub.
 *
 * @group vactory_dynamic_field
 */
class GridTextPanelTest extends UnitTestCase {

  /**
   * Directory of the module.
   */
  private const MODULE = __DIR__ . '/../../..';

  /**
   * The text panel is disabled only when disableText is greater than 0.
   */
  public static function disableTextProvider(): array {
    return [
      'disableText = 1' => [1, FALSE],
      'disableText = 0' => [0, TRUE],
      'disableText = -1' => [-1, TRUE],
    ];
  }

  /**
   * The gallery text panel follows the disableText setting.
   */
  #[DataProvider('disableTextProvider')]
  public function testTextPanelFollowsDisableText(int $disableText, bool $expected): void {
    $attrs = $this->renderAttributes($disableText);
    $result = $this->runGrid(['attrs' => $attrs]);
    $this->assertSame([], $result['errors']);
    $this->assertCount(1, $result['unitegallery']);
    $this->assertSame($expected, $result['unitegallery'][0]['slider_enable_text_panel']);
  }

  /**
   * Renders the widget template and returns the data attributes of the gallery.
   *
   * @param int $disableText
   *   The extra_fields.disableText value.
   *
   * @return array<string, string>
   *   The data-* attributes of the #gallery-grid element.
   */
  private function renderAttributes(int $disableText): array {
    $loader = new FilesystemLoader(self::MODULE . '/widgets/7');
    $twig = new Environment($loader, ['autoescape' => 'html']);
    $twig->addFunction(new TwigFunction('attach_library', static fn() => ''));
    $twig->addFunction(new TwigFunction('get_image_url', static fn() => '/img.jpg'));
    $html = $twig->render('template.html.twig', [
      'content' => [
        [
          'title' => 'Title',
          'description' => 'Description',
          'thumbnail' => ['thumb'],
          'image' => ['image'],
        ],
      ],
      'extra_fields' => [
        'position' => 'right',
        'zoom' => 0,
        'numberCols' => 2,
        'scrollVertical' => 0,
        'EnableArrows' => 0,
        'disableText' => $disableText,
      ],
    ]);
    $start = strpos($html, '<div id="gallery-grid"');
    $this->assertNotFalse($start, 'The gallery element is rendered.');
    $opening = substr($html, $start, strpos($html, '>', $start) - $start);
    preg_match_all('/\s(data-[\w-]+)="([^"]*)"/', $opening, $matches, PREG_SET_ORDER);
    $attrs = [];
    foreach ($matches as $match) {
      $attrs[$match[1]] = $match[2];
    }
    return $attrs;
  }

  /**
   * Runs grid.js in the harness and returns its result.
   *
   * @param array<string, mixed> $scenario
   *   What the page provides (see tests/fixtures/grid-harness.js).
   *
   * @return array{errors: string[], unitegallery: array<int, array<string, mixed>>}
   *   Errors thrown, and the settings of each call to unitegallery.
   */
  private function runGrid(array $scenario): array {
    $node = (new ExecutableFinder())->find('node');
    if ($node === NULL) {
      // The CI image (vactory-ci) has Node: the test must not skip there.
      if (getenv('CI')) {
        $this->fail('Node is not installed.');
      }
      $this->markTestSkipped('Node is not installed.');
    }
    $process = new Process([
      $node,
      self::MODULE . '/tests/fixtures/grid-harness.js',
      $this->root . '/core/misc/drupal.js',
      self::MODULE . '/js/variants/grid.js',
      json_encode((object) $scenario, JSON_THROW_ON_ERROR),
    ]);
    $process->mustRun();
    return json_decode($process->getOutput(), TRUE, 512, JSON_THROW_ON_ERROR);
  }

}
