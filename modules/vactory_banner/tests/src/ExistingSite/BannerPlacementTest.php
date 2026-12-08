<?php

namespace Drupal\Tests\vactory_banner\ExistingSite;

use Drupal\block\BlockInterface;
use Drupal\block\Entity\Block;
use Drupal\block_content\BlockContentInterface;
use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Logger\RfcLoggerTrait;
use Psr\Log\LoggerInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Placement of a new banner by vactory_banner_entity_insert().
 *
 * By the back-office form, as a user allowed to create banners
 * (Redmine #72202), and by code, the way a module or a script saves one.
 *
 * @group vactory_banner
 */
class BannerPlacementTest extends ExistingSiteBase {

  /**
   * Records sent to the "vactory_banner" log channel.
   *
   * @var array
   */
  protected array $logs = [];

  /**
   * Block IDs created by the test, deleted in tearDown().
   *
   * @var string[]
   */
  protected array $blockIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logs = &$this->logs;
    $logger = new class($logs) implements LoggerInterface {
      use RfcLoggerTrait;

      /**
       * Records of the vactory_banner channel.
       *
       * @var array
       */
      protected array $records;

      /**
       * Keeps a reference to the records of the test.
       */
      public function __construct(array &$records) {
        $this->records = &$records;
      }

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if (($context['channel'] ?? '') === 'vactory_banner') {
          $this->records[] = strtr((string) $message, array_filter($context, 'is_scalar'));
        }
      }

    };
    \Drupal::service('logger.factory')->addLogger($logger);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $storage = \Drupal::entityTypeManager()->getStorage('block');
    $storage->resetCache();
    foreach ($storage->loadMultiple($this->blockIds) as $block) {
      $block->delete();
    }
    parent::tearDown();
  }

  /**
   * A banner created with a machine name is placed in the bridge region.
   */
  public function testFormWithMachineNamePlacesTheBanner(): void {
    $suffix = strtolower($this->randomMachineName());
    $this->blockIds[] = 'banner_72202_' . $suffix;

    $banner = $this->submitBannerForm('Banner ' . $suffix, 'banner 72202 ' . $suffix);

    $this->assertNotNull($banner, 'The banner is saved.');
    $block = $this->loadBlock('banner_72202_' . $suffix);
    $this->assertNotNull($block, 'Block ID: the machine name, spaces made underscores.');
    $this->assertSame('block_content:' . $banner->uuid(), $block->getPluginId());
    $this->assertSame(\Drupal::config('system.theme')->get('default'), $block->getTheme());
    $this->assertSame('bridge', $block->getRegion());
    $this->assertTrue($block->status());
  }

  /**
   * Without machine name, the form refuses the banner (unchanged).
   */
  public function testFormWithoutMachineNameIsRefused(): void {
    $label = 'Banner ' . $this->randomMachineName();

    $banner = $this->submitBannerForm($label, '');

    $this->assertSession()->pageTextContains('Machine Name field is required.');
    $this->assertNull($banner, 'No banner is saved.');
  }

  /**
   * A machine name already used as a block ID: banner kept, not placed.
   *
   * The UniqueField constraint of the machine name only looks at content
   * blocks; a placed block of the theme can already have this ID.
   */
  public function testFormWithBlockIdAlreadyUsedKeepsTheBanner(): void {
    $block_id = 'banner_72202_' . strtolower($this->randomMachineName());
    $this->blockIds[] = $block_id;
    $existing = Block::create([
      'id' => $block_id,
      'plugin' => 'system_powered_by_block',
      'theme' => \Drupal::config('system.theme')->get('default'),
      'region' => 'footer',
    ]);
    $existing->save();
    $label = 'Banner ' . $this->randomMachineName();

    $banner = $this->submitBannerForm($label, $block_id);

    $this->assertNotNull($banner, 'The banner is saved.');
    $this->assertSession()->pageTextContains("The banner $label was saved but not placed in a region: the block ID $block_id is already used or is not valid.");
    $block = $this->loadBlock($block_id);
    $this->assertSame('system_powered_by_block', $block->getPluginId(), 'The existing block is untouched.');
    $this->assertSame([], $banner->getInstances());
  }

  /**
   * A machine name that cannot be a block ID: banner kept, not placed.
   */
  public function testFormWithInvalidBlockIdKeepsTheBanner(): void {
    $machine_name = 'home/banner_72202_' . strtolower($this->randomMachineName());
    $label = 'Banner ' . $this->randomMachineName();

    $banner = $this->submitBannerForm($label, $machine_name);

    $this->assertNotNull($banner, 'The banner is saved.');
    $this->assertSession()->pageTextContains("The banner $label was saved but not placed in a region: the block ID $machine_name is already used or is not valid.");
    $this->assertSame([], $banner->getInstances());
  }

  /**
   * A banner saved by code without machine name: kept, not placed, logged.
   *
   * The form requires the machine name; an entity save does not validate
   * it. Before Redmine #72202: "Undefined array key 0", then "The entity
   * does not have an ID", and the banner was not saved.
   */
  public function testSaveWithoutMachineNameKeepsTheBanner(): void {
    $label = 'Banner ' . $this->randomMachineName();
    $banner = BlockContent::create([
      'type' => 'vactory_banner',
      'info' => $label,
    ]);
    $banner->save();
    $this->markEntityForCleanup($banner);

    $this->assertNotNull(BlockContent::load($banner->id()), 'The banner is saved.');
    $this->assertSame([], $banner->getInstances());
    $this->assertContains("The banner $label was not placed in a region: it has no machine name.", $this->logs);
  }

  /**
   * A banner without "Display page title" value renders without warning.
   *
   * The field has a default value; it is empty for a banner saved by code
   * with an empty value, or saved before the field had its default.
   */
  public function testRenderWithoutDisplayPageTitleValue(): void {
    $suffix = strtolower($this->randomMachineName());
    $this->blockIds[] = 'banner_72202_' . $suffix;
    $banner = BlockContent::create([
      'type' => 'vactory_banner',
      'info' => 'Banner ' . $suffix,
      'block_machine_name' => 'banner_72202_' . $suffix,
      'field_vactory_title' => 'Custom title ' . $suffix,
      'field_vactory_flag' => [],
    ]);
    $banner->save();
    $this->markEntityForCleanup($banner);
    $block = $this->loadBlock('banner_72202_' . $suffix);
    $this->assertNotNull($block);

    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings) {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE);
    try {
      $build = \Drupal::entityTypeManager()->getViewBuilder('block')->view($block);
      $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $warnings);
    $this->assertStringContainsString('Custom title ' . $suffix, $html);
  }

  /**
   * Submits the banner add form, returns the saved banner if any.
   */
  protected function submitBannerForm(string $label, string $machine_name): ?BlockContentInterface {
    $this->drupalLogin($this->createUser([
      'access block library',
      'create vactory_banner block content',
    ]));
    $this->drupalGet('block/add/vactory_banner');
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([
      'info[0][value]' => $label,
      'block_machine_name[0][value]' => $machine_name,
    ], 'Save');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('The website encountered an unexpected error');

    $banners = \Drupal::entityTypeManager()->getStorage('block_content')
      ->loadByProperties(['info' => $label]);
    foreach ($banners as $banner) {
      $this->markEntityForCleanup($banner);
    }
    return $banners ? reset($banners) : NULL;
  }

  /**
   * Loads a block from storage, without static cache.
   */
  protected function loadBlock(string $id): ?BlockInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('block');
    $storage->resetCache([$id]);
    return $storage->load($id);
  }

}
