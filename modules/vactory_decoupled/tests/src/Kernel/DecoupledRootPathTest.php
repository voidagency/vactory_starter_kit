<?php

declare(strict_types=1);

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_decoupled\Controller\VccController;
use Drupal\vactory_decoupled\Plugin\Condition\DecoupledRequestPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests root and missing paths when evaluating a block restriction.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
final class DecoupledRootPathTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'path_alias'];

  /**
   * Tests the condition plugin and the controller of the blocks.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testPath(string $path, string $pattern, bool $matches): void {
    $this->installEntitySchema('path_alias');
    $this->container->get('router.builder')->rebuild();
    $definition = [
      'context_definitions' => [
        'path' => new ContextDefinition('string', NULL, FALSE),
      ],
    ];
    $condition = DecoupledRequestPath::create($this->container, ['pages' => $pattern], 'decoupled_request_path', $definition);
    $condition->setContextValue('path', $path);
    $this->assertSame($matches, $condition->evaluate());

    $controller = new class extends VccController {

      /**
       * Exercise the path condition without loading a block.
       */
      public function matches(string $path, string $pattern): bool {
        $this->pathAliasManager = \Drupal::service('path_alias.manager');
        $this->pathMatcher = \Drupal::service('path.matcher');
        return $this->checkBlockVisibilityByPath(['pages' => $pattern], $path);
      }

    };
    $this->assertSame($matches, $controller->matches($path, $pattern));
  }

  /**
   * Provides input paths, patterns and expected visibility decisions.
   */
  public static function paths(): array {
    return [
      'no path' => ['', '/', FALSE],
      'root' => ['/', '/', TRUE],
      'only slashes' => ['///', '/', TRUE],
      'ordinary path' => ['/user/login', '/user/login', TRUE],
      'trailing slashes' => ['/user/login///', '/user/login', TRUE],
      'unrelated page' => ['/user/login', '/', FALSE],
    ];
  }

}
