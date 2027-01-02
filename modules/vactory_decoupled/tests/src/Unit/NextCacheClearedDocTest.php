<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The documentation of hook_next_cache_cleared() tells the empty queries.
 *
 * An empty $query (whole cache) comes from the cache rebuild of Drupal, from
 * the paragraph tools (DuplicateParagraphController) and from
 * vactory_content_sheets, not from a save of a node only (Redmine #73582).
 * The docblock of the example in vactory_decoupled.api.php must name them,
 * and the example must reserve the whole purge to the cache rebuild.
 *
 * @group vactory_decoupled
 */
class NextCacheClearedDocTest extends TestCase {

  /**
   * The docblock of hook_next_cache_cleared() in vactory_decoupled.api.php.
   */
  protected function hookDocblock(): string {
    $file = dirname(__DIR__, 3) . '/vactory_decoupled.api.php';
    $this->assertFileExists($file);
    $source = file_get_contents($file);
    $matched = preg_match('/\/\*\*(.*?)\*\/\s*function hook_next_cache_cleared\(/s', $source, $matches);
    $this->assertSame(1, $matched, 'hook_next_cache_cleared() is documented in vactory_decoupled.api.php.');
    return $matches[1];
  }

  /**
   * The docblock names the calls that pass an empty query.
   */
  public function testEmptyQueryCallersAreDocumented(): void {
    $docblock = $this->hookDocblock();

    $this->assertStringContainsString('cache rebuild of Drupal', $docblock);
    $this->assertStringContainsString('DuplicateParagraphController', $docblock);
    $this->assertStringContainsString('vactory_content_sheets', $docblock);
    $this->assertStringContainsString('$origin', $docblock);
  }

  /**
   * The example reserves the whole purge to the cache rebuild.
   */
  public function testExampleReservesWholePurgeToCacheRebuild(): void {
    $file = dirname(__DIR__, 3) . '/vactory_decoupled.api.php';
    $source = file_get_contents($file);
    $start = strpos($source, 'function hook_next_cache_cleared(');
    $this->assertNotFalse($start);
    // The example is the last function of the file.
    $example = substr($source, $start);

    // The whole purge is called only when the origin is the cache rebuild.
    $this->assertStringContainsString("purgeAll()", $example);
    $this->assertMatchesRegularExpression('/\$query === \[\] && \$origin === \'cache_rebuild\'/', $example);
    // The fourth parameter is optional: existing implementations keep working.
    $this->assertStringContainsString('?string $origin = NULL', $example);
  }

}
