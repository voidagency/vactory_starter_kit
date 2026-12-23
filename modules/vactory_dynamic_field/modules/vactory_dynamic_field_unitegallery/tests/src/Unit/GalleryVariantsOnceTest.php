<?php

namespace Drupal\Tests\vactory_dynamic_field_unitegallery\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each gallery is built once per element (Redmine #73206).
 *
 * The unitegallery library replaces the children of the gallery element with
 * its own markup. The behaviors called it on a global selector at every
 * Drupal.attachBehaviors() call: the second call (any behavior attach after
 * the page load) read that markup and threw "The item should not be image
 * type". Seen on the ten templates, in a browser, under jQuery 3.7.1 and 4.
 *
 * @group vactory_dynamic_field
 */
class GalleryVariantsOnceTest extends UnitTestCase {

  /**
   * Directory of the module.
   */
  private const MODULE = __DIR__ . '/../../..';

  /**
   * Libraries of the module that load a variant script.
   *
   * @return array<string, array{0: string, 1: array}>
   *   Library definitions, keyed by name.
   */
  public static function variantLibraries(): array {
    $libraries = Yaml::decode(file_get_contents(self::MODULE . '/vactory_dynamic_field_unitegallery.libraries.yml'));
    $cases = [];
    foreach ($libraries as $name => $library) {
      foreach (array_keys($library['js'] ?? []) as $script) {
        if (str_starts_with($script, 'js/variants/')) {
          $cases[$name] = [$script, $library['dependencies'] ?? []];
        }
      }
    }
    return $cases;
  }

  /**
   * A variant script initialises its gallery through once(), in the context.
   */
  #[DataProvider('variantLibraries')]
  public function testVariantInitialisesOnce(string $script, array $dependencies): void {
    $this->assertContains('core/once', $dependencies, "$script uses once().");
    $code = file_get_contents(self::MODULE . '/' . $script);
    $this->assertMatchesRegularExpression("/once\\('vactory-unitegallery', '#[\\w-]+', context\\)\\.forEach\\(/", $code, "$script builds its gallery in once('vactory-unitegallery', '#…', context).");
    $this->assertDoesNotMatchRegularExpression('/(\$|jQuery)\(\s*[\'"]#/', $code, "$script selects its gallery outside once().");
  }

  /**
   * The ten variants are covered.
   */
  public function testAllVariantsCovered(): void {
    $this->assertCount(10, self::variantLibraries());
  }

}
