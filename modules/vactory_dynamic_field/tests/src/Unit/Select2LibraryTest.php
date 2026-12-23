<?php

namespace Drupal\Tests\vactory_dynamic_field\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * The Select2 library of the Dynamic Field modal works with jQuery 4.
 *
 * Until 3.4.1 (Redmine #73168), the library read Select2 from the
 * /libraries/jquery.select2 folder of the site, often 4.0.x, which calls
 * jQuery.isArray(), removed in the jQuery 4 of Drupal 11: the modal raised
 * "c.isArray is not a function". The profile now ships Select2 4.1.
 *
 * @group vactory_dynamic_field
 */
class Select2LibraryTest extends UnitTestCase {

  /**
   * The library attached by the Dynamic Field modal.
   */
  const LIBRARY = 'dynamic.libraries.jquery.select2';

  /**
   * Returns the path of the module.
   */
  protected function modulePath(): string {
    return dirname(__DIR__, 3);
  }

  /**
   * Returns the files of the library, relative to the module.
   */
  protected function files(): array {
    $libraries = Yaml::decode(file_get_contents($this->modulePath() . '/vactory_dynamic_field.libraries.yml'));
    $library = $libraries[self::LIBRARY];
    $files = array_keys($library['js']);
    foreach ($library['css'] as $group) {
      $files = array_merge($files, array_keys($group));
    }
    return $files;
  }

  /**
   * The files of the library are shipped by the module.
   */
  public function testFilesAreShipped(): void {
    $files = $this->files();
    $this->assertNotEmpty($files);
    foreach ($files as $file) {
      $this->assertFileExists($this->modulePath() . '/' . $file, "$file is shipped by vactory_dynamic_field (a path starting with / is read from the site).");
    }
  }

  /**
   * The script calls no jQuery function removed in jQuery 4.
   */
  public function testNoFunctionRemovedInJquery4(): void {
    $libraries = Yaml::decode(file_get_contents($this->modulePath() . '/vactory_dynamic_field.libraries.yml'));
    foreach (array_keys($libraries[self::LIBRARY]['js']) as $file) {
      $path = $this->modulePath() . '/' . $file;
      $this->assertFileExists($path);
      $script = file_get_contents($path);
      $this->assertStringContainsString('Select2 4.1', $script);
      // Only Array.isArray(): jQuery.isArray() is removed.
      preg_match_all('/([\w$]+)\.isArray\(/', $script, $matches);
      $this->assertSame([], array_values(array_diff(array_unique($matches[1]), ['Array'])), "$file calls jQuery.isArray().");
      $this->assertDoesNotMatchRegularExpression('/[\w$]\.(isFunction|isNumeric|isWindow|camelCase|parseJSON)\(/', $script, "$file calls a jQuery function removed in jQuery 4.");
    }
  }

}
