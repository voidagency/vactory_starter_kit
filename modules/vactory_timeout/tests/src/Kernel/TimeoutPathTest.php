<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_timeout\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\path_alias\AliasManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Checks that root paths reach the alias manager as absolute paths.
 *
 * @group vactory_timeout
 */
#[RunTestsInSeparateProcesses]
final class TimeoutPathTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'path_alias', 'vactory_timeout'];

  /**
   * Tests the path seen by the timeout hook during page rendering.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testCurrentPath(string $path, string $expected): void {
    $this->installEntitySchema('path_alias');
    $name = 'vactory_timeout.settings';
    $original = $GLOBALS['config'][$name] ?? NULL;
    $GLOBALS['config'][$name] = [
      'paths' => '/unrelated',
      'paths_authorisation' => TRUE,
    ];
    $this->container->get('config.factory')->reset($name);

    $stack = $this->container->get('request_stack');
    $request = Request::create('/');
    $stack->push($request);
    try {
      $this->container->get('path.current')->setPath($path, $request);
      $page = [];
      vactory_timeout_page_attachments($page);
      $this->assertSame([], $page);

      // Verify the exact path as well as the real service call above.
      $manager = $this->createMock(AliasManagerInterface::class);
      $manager->expects($this->once())
        ->method('getAliasByPath')
        ->with($expected)
        ->willReturn($expected);
      $this->container->set('path_alias.manager', $manager);
      $page = [];
      vactory_timeout_page_attachments($page);
      $this->assertSame([], $page);
      $this->assertSame($path, $this->container->get('path.current')->getPath($request));
    }
    finally {
      $stack->pop();
      if ($original === NULL) {
        unset($GLOBALS['config'][$name]);
      }
      else {
        $GLOBALS['config'][$name] = $original;
      }
      $this->container->get('config.factory')->reset($name);
    }
  }

  /**
   * Provides current paths and their expected values for alias lookup.
   */
  public static function paths(): array {
    return [
      'empty' => ['', '/'],
      'root' => ['/', '/'],
      'multiple slashes' => ['///', '/'],
      'ordinary path' => ['/node/7', '/node/7'],
      'trailing slashes' => ['/node/7//', '/node/7'],
    ];
  }

}
