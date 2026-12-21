<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\TwigExtension\PlaceholderImageExtension;

/**
 * Placeholder images of the templates are shipped by the profile.
 *
 * The previews of the dynamic field widgets (static.html.twig) loaded their
 * images from an external placeholder service (Redmine #72981). Each preview
 * of the profile is rendered: nothing it loads comes from another host. The
 * Twig function vactory_placeholder_image() serves a shipped image.
 *
 * @group vactory_core
 */
class PlaceholderImageTwigTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test renders
   * templates, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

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
    $this->installWithDependencies(['vactory_core']);
  }

  /**
   * The function gives the shipped image of the closest aspect ratio.
   */
  public function testPlaceholderImage(): void {
    $base = base_path() . $this->container->get('extension.list.module')->getPath('vactory_core') . '/' . PlaceholderImageExtension::DIRECTORY . '/';
    $cases = [
      '{{ vactory_placeholder_image(50, 50) }}' => 'placeholder-1x1.jpg',
      '{{ vactory_placeholder_image(300, 450) }}' => 'placeholder-2x3.jpg',
      '{{ vactory_placeholder_image(255, 155) }}' => 'placeholder-5x3.jpg',
      '{{ vactory_placeholder_image(1000, 500) }}' => 'placeholder-2x1.jpg',
      '{{ vactory_placeholder_image(1140, 500) }}' => 'placeholder-7x3.jpg',
      '{{ vactory_placeholder_image(2000, 600) }}' => 'placeholder-10x3.jpg',
      '{{ vactory_placeholder_image(2500, 250) }}' => 'placeholder-6x1.jpg',
    ];
    foreach ($cases as $template => $name) {
      $this->assertSame($base . $name, $this->renderTwig($template), $template);
    }
  }

  /**
   * Each image listed is shipped, with the size listed.
   */
  public function testImagesAreShipped(): void {
    $directory = $this->root . '/' . $this->container->get('extension.list.module')->getPath('vactory_core') . '/' . PlaceholderImageExtension::DIRECTORY;
    foreach (PlaceholderImageExtension::IMAGES as $name => [$width, $height]) {
      $size = getimagesize("$directory/$name");
      $this->assertNotFalse($size, $name);
      $this->assertSame([$width, $height], [$size[0], $size[1]], $name);
      $this->assertLessThan(50 * 1024, filesize("$directory/$name"), $name);
    }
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
      // poster attributes (images, iframes, scripts) and CSS url().
      preg_match_all('~(?:\\b(?:src|srcset|bg|poster)\\s*=\\s*["\']|url\\(\\s*["\']?)\\s*((?:https?:)?//[^"\'\\s)]+)~i', $html, $matches);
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
