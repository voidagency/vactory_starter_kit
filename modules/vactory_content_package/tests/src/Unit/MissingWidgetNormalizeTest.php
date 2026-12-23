<?php

namespace Drupal\Tests\vactory_content_package\Unit;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileUrlGeneratorInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_content_package\Services\ContentPackageManager;
use Drupal\vactory_dynamic_field\WidgetsManager;

/**
 * Content package export and import of a Dynamic Field whose widget is lost.
 *
 * WidgetsManager::loadSettings() gives [] for a widget not found (module not
 * enabled, settings.yml removed; Redmine #72244, it logs the widget). The
 * value is then exported and imported as is, without normalization.
 *
 * @group vactory_content_package
 */
class MissingWidgetNormalizeTest extends UnitTestCase {

  /**
   * Stored data of the widget.
   */
  const WIDGET_DATA = [
    0 => ['image' => '12', 'date' => '2026-12-07'],
    'extra_field' => ['title' => 'Title'],
  ];

  /**
   * Content package manager whose widgets are not found.
   *
   * @var \Drupal\vactory_content_package\Services\ContentPackageManager
   */
  protected ContentPackageManager $manager;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $widgets_manager = $this->createMock(WidgetsManager::class);
    $widgets_manager->method('loadSettings')->willReturn([]);
    $this->manager = new ContentPackageManager(
      $this->createMock(EntityTypeManagerInterface::class),
      $this->createMock(FileUrlGeneratorInterface::class),
      $this->createMock(EntityFieldManagerInterface::class),
      $widgets_manager,
      $this->createMock(EntityRepositoryInterface::class),
    );
  }

  /**
   * Export: the value is kept as is.
   */
  public function testNormalize(): void {
    $value = $this->manager->normalizeFieldWysiwygDynamic([
      [
        'widget_id' => 'vactory_splashscreen:splash-screen',
        'widget_data' => json_encode(static::WIDGET_DATA),
      ],
    ], []);

    $this->assertSame([
      'widget_id' => 'vactory_splashscreen:splash-screen',
      'widget_data' => static::WIDGET_DATA,
    ], $value);
  }

  /**
   * Import: the value is kept as is.
   */
  public function testDenormalize(): void {
    $value = [
      'widget_id' => 'vactory_splashscreen:splash-screen',
      'widget_data' => static::WIDGET_DATA,
    ];

    $this->assertSame($value, $this->manager->denormalizeFieldWysiwygDynamic($value, []));
  }

}
