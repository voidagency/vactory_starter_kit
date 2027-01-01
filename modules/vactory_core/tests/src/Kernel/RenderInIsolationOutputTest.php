<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A render array is rendered to its markup by renderInIsolation().
 *
 * The profile replaced every isolated render call by renderInIsolation()
 * (Redmine #72240); the returned string must be the markup of the render
 * array, as before.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class RenderInIsolationOutputTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * A simple render array is rendered to its markup.
   */
  public function testRenderInIsolationReturnsMarkup(): void {
    $renderer = $this->container->get('renderer');
    $build = ['#markup' => 'Hello'];

    $this->assertSame('Hello', (string) $renderer->renderInIsolation($build));
  }

  /**
   * A nested render array is rendered to its markup.
   */
  public function testRenderInIsolationReturnsNestedMarkup(): void {
    $renderer = $this->container->get('renderer');
    $build = [
      '#prefix' => '<div>',
      '#suffix' => '</div>',
      'item' => ['#markup' => 'World'],
    ];

    $this->assertSame('<div>World</div>', (string) $renderer->renderInIsolation($build));
  }

  /**
   * The output is the same as the deprecated method it replaces.
   *
   * The tests are out of the search of the guardrail NoRenderPlainCallsTest:
   * this test calls the deprecated method on purpose.
   */
  public function testRenderInIsolationMatchesRenderPlain(): void {
    $renderer = $this->container->get('renderer');
    $build = [
      '#prefix' => '<div>',
      '#suffix' => '</div>',
      'item' => ['#markup' => 'World'],
    ];
    $isolated = $build;
    $plain = $build;

    $this->assertSame(
      (string) $renderer->renderInIsolation($isolated),
      (string) $renderer->renderPlain($plain)
    );
  }

}
