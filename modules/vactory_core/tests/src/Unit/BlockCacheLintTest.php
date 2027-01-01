<?php

namespace Drupal\Tests\vactory_core\Unit;

use Composer\InstalledVersions;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The block cache check of the pre-commit hook (Redmine #73249).
 *
 * The hook passes the files of the commit to scripts/githooks/lint/Blocks.php
 * (scripts/githooks/pre_commit.sh). The check looks at the block files among
 * them, in the modules and in their submodules, and fails on a block without
 * cache implementation. Files of the commit that are not block files are not
 * checked.
 *
 * @group vactory_core
 */
class BlockCacheLintTest extends UnitTestCase {

  /**
   * A block file of a submodule, without cache implementation.
   */
  private const SUBMODULE_BLOCK = 'modules/vactory_search/modules/vactory_frequent_searches/src/Plugin/Block/TmpBlockCacheLint.php';

  /**
   * A block file of a main module, without cache implementation.
   */
  private const MAIN_BLOCK = 'modules/vactory_news/src/Plugin/Block/TmpBlockCacheLint.php';

  /**
   * A block file in a folder of Plugin/Block, without cache implementation.
   */
  private const FOLDER_BLOCK = 'modules/vactory_news/src/Plugin/Block/TmpFolder/TmpBlockCacheLint.php';

  /**
   * A file of the profile that is not a block.
   */
  private const UNRELATED_FILE = 'modules/vactory_news/vactory_news.module';

  /**
   * The mailchimp newsletter block, in a submodule.
   */
  private const MAILCHIMP_BLOCK = 'modules/vactory_newsletter/modules/vactory_mailchimp_newsletter/src/Plugin/Block/NewsletterBlockFiltredByTaxonomy.php';

  /**
   * A block without any cache implementation.
   */
  private const CODE = <<<'PHP'
<?php

namespace Drupal\tmp\Plugin\Block;

use Drupal\Core\Block\BlockBase;

/**
 * A block without cache.
 *
 * @Block(
 *   id = "tmp_block_cache_lint",
 *   admin_label = @Translation("Tmp")
 * )
 */
class TmpBlockCacheLint extends BlockBase {

  /**
   * {@inheritDoc}
   */
  public function build() {
    return [
      '#markup' => 'Hello',
    ];
  }

}

PHP;

  /**
   * Files created by the tests, removed afterwards.
   */
  private array $created = [];

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void {
    foreach ($this->created as $file) {
      @unlink($file);
    }
    @rmdir(dirname(__DIR__, 5) . '/' . dirname(self::FOLDER_BLOCK));
    parent::tearDown();
  }

  /**
   * A block file of a submodule without cache is reported (Redmine #73249).
   */
  public function testSubmoduleBlockWithoutCacheIsReported(): void {
    $file = $this->createBlockFile(self::SUBMODULE_BLOCK);
    $result = $this->runCheck($file);
    $this->assertSame(1, $result['exit']);
    $this->assertStringContainsString('No cache implementation found', $result['output']);
    $this->assertStringContainsString(basename($file), $result['output']);
  }

  /**
   * The mailchimp newsletter block declares a cache implementation.
   *
   * The check inspects the file of the submodule: a block without cache in
   * the same submodule is reported, the mailchimp block is not.
   */
  public function testMailchimpBlockHasCache(): void {
    $result = $this->runCheck(self::MAILCHIMP_BLOCK);
    $this->assertSame(0, $result['exit']);
    $this->assertStringNotContainsString('No cache implementation found', $result['output']);

    $bad = $this->createBlockFile(self::SUBMODULE_BLOCK);
    $result = $this->runCheck(self::MAILCHIMP_BLOCK, $bad);
    $this->assertSame(1, $result['exit']);
    $this->assertStringContainsString('No cache implementation found', $result['output']);
    $this->assertStringContainsString(basename($bad), $result['output']);
    $this->assertStringNotContainsString(basename(self::MAILCHIMP_BLOCK), $result['output']);
  }

  /**
   * A commit without block files checks nothing.
   *
   * Even with a bad block file in the repository.
   */
  public function testUnrelatedFileIsNotChecked(): void {
    $this->createBlockFile(self::SUBMODULE_BLOCK);
    $result = $this->runCheck(self::UNRELATED_FILE);
    $this->assertSame(0, $result['exit']);
    $this->assertSame('', trim($result['output']));
  }

  /**
   * A commit without a PHP file checks no block.
   *
   * The whole hook is run in a tree of its own: a block without cache is in
   * the tree, the commit holds a text file only.
   */
  public function testCommitWithoutPhpFileChecksNoBlock(): void {
    $root = dirname(__DIR__, 5);
    $tree = sys_get_temp_dir() . '/' . uniqid('block_cache_lint_');
    $block = $tree . '/' . self::MAIN_BLOCK;
    mkdir(dirname($block), 0777, TRUE);
    file_put_contents($block, self::CODE);
    file_put_contents($tree . '/README.md', "Text\n");
    mkdir($tree . '/scripts');
    symlink(dirname(InstalledVersions::getInstallPath('squizlabs/php_codesniffer'), 2), $tree . '/vendor');
    $command = 'cp -r ' . escapeshellarg($root . '/scripts/githooks') . ' scripts/ && git init -q . && git add README.md && bash scripts/githooks/pre_commit.sh';
    $process = proc_open(['bash', '-c', $command . ' 2>&1'], [1 => ['pipe', 'w']], $pipes, $tree);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    unlink($tree . '/vendor');
    (new Filesystem())->remove($tree);

    $this->assertStringNotContainsString('No cache implementation found', $output);
    $this->assertSame(0, $exit, $output);
  }

  /**
   * A block file of a main module without cache is still reported.
   */
  public function testMainModuleBlockWithoutCacheIsReported(): void {
    $file = $this->createBlockFile(self::MAIN_BLOCK);
    $result = $this->runCheck($file);
    $this->assertSame(1, $result['exit']);
    $this->assertStringContainsString('No cache implementation found', $result['output']);
    $this->assertStringContainsString(basename($file), $result['output']);
  }

  /**
   * A block file in a folder of Plugin/Block without cache is reported.
   *
   * With the files of the commit, and when all blocks are checked.
   */
  public function testBlockInFolderWithoutCacheIsReported(): void {
    mkdir(dirname(__DIR__, 5) . '/' . dirname(self::FOLDER_BLOCK));
    $file = $this->createBlockFile(self::FOLDER_BLOCK);
    foreach ([[$file], []] as $files) {
      $result = $this->runCheck(...$files);
      $this->assertSame(1, $result['exit']);
      $this->assertStringContainsString('TmpFolder/' . basename($file), $result['output']);
    }
  }

  /**
   * The @todo on the submodule coverage is gone (Redmine #73249).
   */
  public function testTodoIsRemoved(): void {
    $script = file_get_contents(dirname(__DIR__, 5) . '/scripts/githooks/lint/Blocks.php');
    $this->assertStringNotContainsString('@todo', $script);
    $this->assertStringNotContainsString('not checked yet', $script);
  }

  /**
   * Creates a block file of the profile, removed at the end of the test.
   */
  private function createBlockFile(string $relative): string {
    $path = dirname(__DIR__, 5) . '/' . $relative;
    file_put_contents($path, self::CODE);
    $this->created[] = $path;
    return $relative;
  }

  /**
   * Runs the check on the given files, as the pre-commit hook does.
   *
   * @return array
   *   The exit code and the output of the check.
   */
  private function runCheck(string ...$files): array {
    $root = dirname(__DIR__, 5);
    $script = $root . '/scripts/githooks/lint/Blocks.php';
    $vendor = InstalledVersions::getInstallPath('squizlabs/php_codesniffer');
    $env = getenv();
    $env['VACTORY_HOOK_VENDOR'] = dirname(dirname($vendor));
    $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $process = proc_open(array_merge([PHP_BINARY, $script], $files), $descriptors, $pipes, $root, $env);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    return ['exit' => $exit, 'output' => $output];
  }

}
