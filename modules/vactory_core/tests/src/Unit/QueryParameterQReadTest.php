<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks how the modules of the profile read the "q" query parameter.
 *
 * "q" is an array for pre-filtered listings (?q[theme]=x) and a string for the
 * front search (?q=word). Since symfony/http-foundation 6, InputBag::all('q')
 * throws a BadRequestException ("Unexpected value for parameter") when "q" is
 * a string. Read it with all()['q'] ?? [] and check is_array() before use
 * (Redmine #72709).
 *
 * @group vactory_core
 */
class QueryParameterQReadTest extends UnitTestCase {

  /**
   * The pattern of a keyed all() read of "q".
   */
  protected const PATTERN = '/->all\(\s*([\'"])q\1\s*\)/';

  /**
   * The pattern finds the keyed read, and not the tolerant one.
   */
  public function testPatternMatchesKeyedRead(): void {
    $this->assertMatchesRegularExpression(self::PATTERN, '$query = \Drupal::request()->query->all("q");');
    $this->assertMatchesRegularExpression(self::PATTERN, "\$query = \$request->query->all( 'q' );");
    $this->assertDoesNotMatchRegularExpression(self::PATTERN, '$query = \Drupal::request()->query->all()["q"] ?? [];');
    $this->assertDoesNotMatchRegularExpression(self::PATTERN, "\$filters = \$request->query->all('filter');");
  }

  /**
   * No PHP file of the modules reads "q" with a keyed all().
   */
  public function testNoKeyedAllReadOfQ(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS)),
      '/\.(php|module|inc|install|theme)$/'
    );
    foreach ($files as $file) {
      $path = $file->getPathname();
      // This file holds examples of the read.
      if (realpath($path) === __FILE__) {
        continue;
      }
      foreach (file($path) as $number => $line) {
        if (preg_match(self::PATTERN, $line)) {
          $found[] = substr($path, strlen($profile) + 1) . ':' . ($number + 1);
        }
      }
    }
    sort($found);
    $this->assertSame([], $found, '"q" may be a string: read it with $request->query->all()["q"] ?? [] and check is_array() (Redmine #72709).');
  }

}
