<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\TwigExtension\PlaceholderImageExtension;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Placeholder images of the templates are built by the profile.
 *
 * The previews of the dynamic field widgets (static.html.twig) loaded their
 * images from an external placeholder service (Redmine #72981). Each preview
 * of the profile is rendered: nothing it loads comes from another host. The
 * Twig function vactory_placeholder_image() gives an inline SVG of the size
 * asked.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class PlaceholderImageTwigTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // Without its config: the test renders templates, not config.
    $this->enableWithDeclaredDependencies('vactory_core');
  }

  /**
   * The function gives an inline SVG image of the exact size asked.
   *
   * The external service served an image of the size asked: a template that
   * does not size its images keeps its layout.
   */
  public function testPlaceholderImage(): void {
    foreach ([[50, 50], [135, 40], [300, 450], [2500, 250]] as [$width, $height]) {
      $uri = $this->renderTwig("{{ vactory_placeholder_image($width, $height) }}");
      $this->assertStringStartsWith('data:image/svg+xml,', $uri);
      // Usable as is in a quoted attribute and in CSS url('…').
      $this->assertDoesNotMatchRegularExpression('~["\'<>\s]~', $uri);
      $svg = simplexml_load_string(rawurldecode(substr($uri, strlen('data:image/svg+xml,'))));
      $this->assertNotFalse($svg);
      $this->assertSame([(string) $width, (string) $height], [(string) $svg['width'], (string) $svg['height']]);
    }
  }

  /**
   * Out of range sizes are bounded.
   */
  public function testSizeIsBounded(): void {
    $svg = simplexml_load_string(rawurldecode(substr(PlaceholderImageExtension::placeholderImage(0, 99999), strlen('data:image/svg+xml,'))));
    $this->assertSame('1', (string) $svg['width']);
    $this->assertSame((string) PlaceholderImageExtension::MAX_SIDE, (string) $svg['height']);
  }

  /**
   * No preview of a widget of the profile loads a resource from another host.
   */
  public function testPreviewsLoadNothingRemote(): void {
    $profile = dirname(__DIR__, 5);
    $templates = glob($profile . '/modules/vactory_dynamic_field/modules/*/widgets/*/static.html.twig');
    $this->assertNotEmpty($templates);
    $remote = [];
    foreach ($templates as $path) {
      $html = $this->renderTwig(file_get_contents($path), [
        'content' => ['image_placeholder' => 'data:image/gif;base64,R0lGODlhAQABAAAAACw='],
      ]);
      // What the browser loads by itself: src, data-src, srcset, data-bg,
      // data-background, poster attributes (images, iframes, scripts) and CSS
      // url().
      preg_match_all('~(?:\\b(?:src|srcset|bg|background|poster)\\s*=\\s*["\']|url\\(\\s*["\']?)\\s*((?:https?:)?//[^"\'\\s)]+)~i', $html, $matches);
      foreach (array_unique($matches[1]) as $url) {
        $remote[] = substr($path, strlen($profile) + 1) . ': ' . $url;
      }
    }
    $this->assertSame([], $remote, 'Use vactory_placeholder_image(width, height) for an image or a video of a preview.');
  }

  /**
   * Renders an inline Twig template.
   */
  private function renderTwig(string $template, array $context = []): string {
    $build = ['#type' => 'inline_template', '#template' => $template, '#context' => $context];
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

}
