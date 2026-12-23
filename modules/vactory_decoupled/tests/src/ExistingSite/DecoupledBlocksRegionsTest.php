<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\block_content\BlockContentInterface;
use Drupal\block_content\Entity\BlockContent;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\vactory_decoupled\Controller\BlocksController;

/**
 * Blocks of the theme regions, as the decoupled front reads them.
 *
 * The front reads the blocks of a page in the "internal_blocks" attribute of
 * the node in JSON:API (BlocksManager::getBlocksByNode()). The test places
 * blocks in every region of the default theme, for the front theme and for
 * the administration theme (which hides regions), with and without
 * visibility conditions, then compares the whole list of these blocks read
 * by an anonymous visitor over HTTP. BlocksController (no route since
 * vactory_decoupled 2.x, kept as a class, deprecated) is called directly.
 *
 * Characterization (Redmine #72292): written and passed on the code that
 * called system_region_list(), unchanged with CoreCompat::visibleRegions().
 *
 * @group vactory_decoupled
 */
class DecoupledBlocksRegionsTest extends VactoryExistingSiteBase {

  /**
   * Prefix of the ids of the blocks placed by the test.
   */
  protected string $prefix;

  /**
   * Content block shown by the placed blocks.
   */
  protected BlockContentInterface $blockContent;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->prefix = 'vsk_regions_' . strtolower($this->randomMachineName(6)) . '_';
    $this->blockContent = BlockContent::create([
      'type' => 'vactory_block_component',
      'info' => 'Regions test ' . $this->randomMachineName(8),
    ]);
    $this->blockContent->save();
    $this->markEntityForCleanup($this->blockContent);
  }

  /**
   * Front theme (every region visible): one block per region.
   */
  public function testFrontTheme(): void {
    $this->assertThemeBlocks('vactory');
  }

  /**
   * Administration theme: blocks of its hidden regions are left out.
   */
  public function testAdministrationTheme(): void {
    $this->assertThemeBlocks('claro');
  }

  /**
   * Places the blocks in a theme made default, then compares the front list.
   */
  private function assertThemeBlocks(string $theme): void {
    $this->modifyConfigValue('system.theme', 'default', $theme);
    $info = \Drupal::service('extension.list.theme')->getExtensionInfo($theme);
    $regions = array_keys($info['regions']);
    $hidden = $info['regions_hidden'] ?? [];
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Regions ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
    ]);
    $plugin = 'block_content:' . $this->blockContent->uuid();

    $expected = [];
    foreach ($regions as $weight => $region) {
      $block = $this->placeBlock($theme, $region, $plugin, $weight);
      if (!in_array($region, $hidden, TRUE)) {
        $expected[] = $this->expectedBlock($block);
      }
    }
    $visible_region = $regions[0];
    // Shown: visibility on the page path and on its content type.
    $expected[] = $this->expectedBlock($this->placeBlock($theme, $visible_region, $plugin, 50, [
      'request_path' => [
        'id' => 'request_path',
        'pages' => '/node/' . $node->id(),
        'negate' => FALSE,
      ],
    ]));
    $expected[] = $this->expectedBlock($this->placeBlock($theme, $visible_region, $plugin, 51, [
      'entity_bundle:node' => [
        'id' => 'entity_bundle:node',
        'bundles' => ['vactory_page' => 'vactory_page'],
        'negate' => FALSE,
        'context_mapping' => ['node' => '@node.node_route_context:node'],
      ],
    ]));
    // Left out: other path, other content type, disabled, not a content block.
    $this->placeBlock($theme, $visible_region, $plugin, 52, [
      'request_path' => [
        'id' => 'request_path',
        'pages' => '/vsk-other-page',
        'negate' => FALSE,
      ],
    ]);
    $this->placeBlock($theme, $visible_region, $plugin, 53, [
      'entity_bundle:node' => [
        'id' => 'entity_bundle:node',
        'bundles' => ['vsk_other_bundle' => 'vsk_other_bundle'],
        'negate' => FALSE,
        'context_mapping' => ['node' => '@node.node_route_context:node'],
      ],
    ]);
    $this->placeBlock($theme, $visible_region, $plugin, 54)->disable()->save();
    $this->placeBlock($theme, $visible_region, 'system_powered_by_block', 55);

    $json = $this->fetchNodeJsonApi($node, $node->language()->getId());
    $blocks = array_values(array_filter(
      $json['data']['attributes']['internal_blocks'] ?? [],
      fn(array $block) => str_starts_with($block['id'] ?? '', $this->prefix),
    ));
    $this->assertSame($expected, $blocks);

    $this->assertControllerBlocks($theme, $regions, $hidden);
  }

  /**
   * BlocksController lists the blocks of the visible regions, disabled too.
   */
  private function assertControllerBlocks(string $theme, array $regions, array $hidden): void {
    $theme_manager = \Drupal::theme();
    $active = $theme_manager->getActiveTheme();
    $theme_manager->setActiveTheme(\Drupal::service('theme.initialization')->initTheme($theme));
    // The JSON:API subrequest made for the block content emits deprecations
    // of core and contrib (PHP 8.1+) unrelated to this test; the class itself
    // is deprecated (Redmine #72859), see BlocksControllerDeprecationTest.
    $error_level = error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    try {
      $response = \Drupal::classResolver(BlocksController::class)->index();
    }
    finally {
      error_reporting($error_level);
      $theme_manager->setActiveTheme($active);
    }
    $listed = [];
    foreach (json_decode($response->getContent(), TRUE)['blocks'] as $block) {
      if (str_starts_with($block['id'], $this->prefix)) {
        $listed[] = [$block['region'], $block['plugin'], $block['weight']];
      }
    }
    sort($listed);

    $expected = [];
    foreach (array_values(array_diff($regions, $hidden)) as $region) {
      $expected[] = [$region, 'block_content:' . $this->blockContent->uuid(), array_search($region, $regions, TRUE)];
    }
    foreach ([50, 51, 52, 53, 54] as $weight) {
      $expected[] = [$regions[0], 'block_content:' . $this->blockContent->uuid(), $weight];
    }
    $expected[] = [$regions[0], 'system_powered_by_block', 55];
    sort($expected);
    $this->assertSame($expected, $listed);
  }

  /**
   * Places a block of the test.
   */
  private function placeBlock(string $theme, string $region, string $plugin, int $weight, array $visibility = []): Block {
    $block = Block::create([
      'id' => $this->prefix . $theme . '_' . $weight,
      'theme' => $theme,
      'region' => $region,
      'plugin' => $plugin,
      'weight' => $weight,
      'settings' => [
        'label' => 'Regions block ' . $weight,
        'label_display' => '0',
      ],
      'visibility' => $visibility,
    ]);
    $block->setThirdPartySetting('block_class', 'classes', 'vsk-regions-' . $weight);
    $block->save();
    $this->markEntityForCleanup($block);
    return $block;
  }

  /**
   * A block as the front reads it in internal_blocks.
   */
  private function expectedBlock(Block $block): array {
    return [
      'id' => $block->id(),
      'label' => $block->label(),
      'region' => $block->getRegion(),
      'plugin' => $block->getPluginId(),
      'weight' => $block->getWeight(),
      'classification' => 'default',
      'content' => [],
      'classes' => 'vsk-regions-' . $block->getWeight(),
      'body_classes' => '',
      'html_classes' => '',
      'container' => 'narrow_width',
      'container_spacing' => 'small_space',
    ];
  }

}
