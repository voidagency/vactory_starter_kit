<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Tables named in a raw SQL query are between braces.
 *
 * Connection::query() adds the table prefix only to a name written as
 * {table}. Without braces, the query reads the table without prefix: it
 * works on a site without prefix, and fails on a site whose database has a
 * prefix and in the Kernel tests under MySQL, which prefix every table
 * (Redmine #72857: hook_install() of vactory_content_package, outbound path
 * processor of vactory_locator). Under SQLite, the tables of a test are in
 * an attached database, found without prefix: the error does not show.
 *
 * @group vactory_core
 */
class RawSqlTablePrefixTest extends UnitTestCase {

  /**
   * Extensions of the files searched.
   */
  private const EXTENSIONS = ['php', 'module', 'install', 'inc', 'theme', 'profile'];

  /**
   * Directories not searched.
   */
  private const SKIPPED_DIRECTORIES = ['.git', 'vendor', 'node_modules', 'tests'];

  /**
   * A table named after FROM, JOIN, UPDATE or INTO, without braces.
   */
  private const TABLE_WITHOUT_BRACES = '/\b(?:FROM|JOIN|UPDATE|INTO)\s+([a-z_][a-z0-9_]*)\b/i';

  /**
   * No string of the profile holds a SQL query on a table without braces.
   */
  public function testTablesBetweenBraces(): void {
    $found = [];
    $root = dirname(__DIR__, 5);
    foreach ($this->files($root) as $path) {
      foreach (token_get_all(file_get_contents($path)) as $token) {
        if (!is_array($token) || !in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], TRUE)) {
          continue;
        }
        if ($this->isSql($token[1]) && preg_match_all(self::TABLE_WITHOUT_BRACES, $token[1], $matches)) {
          $found[] = substr($path, strlen($root) + 1) . ':' . $token[2] . ': ' . implode(', ', $matches[1]);
        }
      }
    }
    $this->assertSame([], $found, 'Tables of raw SQL queries without braces: write {table}.');
  }

  /**
   * Whether a string literal is (the start of) a SQL query.
   *
   * A statement in capitals, or in lower case with a SQL clause: interface
   * texts ("Select fields to exclude from…") are not queries.
   */
  private function isSql(string $literal): bool {
    $text = ltrim($literal, "'\" \n\t");
    if (preg_match('/^(SELECT|UPDATE|DELETE|INSERT|FROM|(LEFT |INNER |RIGHT )?JOIN)\b/', $text)) {
      return TRUE;
    }
    return preg_match('/^(select|update|delete|insert)\b/i', $text) && preg_match('/\b(where|set|values)\b/i', $text);
  }

  /**
   * Lists the files searched under the given directory.
   */
  private function files(string $root): \Generator {
    $directory = new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS);
    $filter = new \RecursiveCallbackFilterIterator($directory, function (\SplFileInfo $file): bool {
      if ($file->isDir()) {
        return !in_array($file->getFilename(), self::SKIPPED_DIRECTORIES, TRUE);
      }
      return in_array($file->getExtension(), self::EXTENSIONS, TRUE);
    });
    foreach (new \RecursiveIteratorIterator($filter) as $file) {
      yield $file->getPathname();
    }
  }

}
