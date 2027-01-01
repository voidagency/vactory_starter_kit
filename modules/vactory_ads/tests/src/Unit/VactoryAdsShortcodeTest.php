<?php

namespace Drupal\Tests\vactory_ads\Unit;

use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\ContentEntityStorageInterface;
use Drupal\Core\Entity\EntityViewBuilder;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_ads\Plugin\Shortcode\VactoryAdsShortcode;

/**
 * Tests the ads shortcode output when there is nothing to display.
 *
 * @coversDefaultClass \Drupal\vactory_ads\Plugin\Shortcode\VactoryAdsShortcode
 * @group vactory_ads
 */
class VactoryAdsShortcodeTest extends UnitTestCase {

  /**
   * The block content storage mock.
   *
   * @var \Drupal\Core\Entity\ContentEntityStorageInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $storage;

  /**
   * The block content view builder mock.
   *
   * @var \Drupal\Core\Entity\EntityViewBuilder|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $viewBuilder;

  /**
   * The renderer mock.
   *
   * @var \Drupal\Core\Render\RendererInterface|\PHPUnit\Framework\MockObject\MockObject
   */
  protected $renderer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $this->storage = $this->createMock(ContentEntityStorageInterface::class);
    $this->viewBuilder = $this->createMock(EntityViewBuilder::class);
    $this->renderer = $this->createMock(RendererInterface::class);

    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('block_content')->willReturn($this->storage);
    $entity_type_manager->method('getViewBuilder')->with('block_content')->willReturn($this->viewBuilder);

    $entity_type_repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $entity_type_repository->method('getEntityTypeFromClass')->with(BlockContent::class)->willReturn('block_content');

    $container = new ContainerBuilder();
    $container->set('entity_type.manager', $entity_type_manager);
    $container->set('entity_type.repository', $entity_type_repository);
    $container->set('renderer', $this->renderer);
    $container->set('string_translation', $this->getStringTranslationStub());
    \Drupal::setContainer($container);
  }

  /**
   * An id that matches no block renders nothing.
   *
   * @covers ::process
   */
  public function testMissingBlockReturnsEmptyString(): void {
    $this->storage->method('load')->with(999)->willReturn(NULL);

    $result = $this->createShortcode()->process(['id' => '999'], '');

    $this->assertSame('', $result);
    $this->renderer->expects($this->never())->method('renderInIsolation');
  }

  /**
   * An empty block view renders nothing.
   *
   * @covers ::process
   */
  public function testEmptyBlockViewReturnsEmptyString(): void {
    $block = $this->createMock(BlockContent::class);
    $this->storage->method('load')->with(12)->willReturn($block);
    $this->viewBuilder->method('view')->with($block, 'full')->willReturn([]);

    $result = $this->createShortcode()->process(['id' => '12'], '');

    $this->assertSame('', $result);
    $this->renderer->expects($this->never())->method('renderInIsolation');
  }

  /**
   * An existing block with a non-empty view is rendered in isolation.
   *
   * @covers ::process
   */
  public function testExistingBlockReturnsRenderedOutput(): void {
    $block = $this->createMock(BlockContent::class);
    $build = ['#markup' => '<div>ad</div>'];
    $this->storage->method('load')->with(12)->willReturn($block);
    $this->viewBuilder->method('view')->with($block, 'full')->willReturn($build);
    $this->renderer->expects($this->once())
      ->method('renderInIsolation')
      ->with($build)
      ->willReturn('<div>ad</div>');

    $result = $this->createShortcode()->process(['id' => '12'], '');

    $this->assertSame('<div>ad</div>', $result);
  }

  /**
   * Builds the shortcode plugin.
   */
  protected function createShortcode(): VactoryAdsShortcode {
    return new VactoryAdsShortcode([], 'ads', [
      'provider' => 'vactory_ads',
    ]);
  }

}
