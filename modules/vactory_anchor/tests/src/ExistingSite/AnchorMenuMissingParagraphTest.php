<?php

namespace Drupal\Tests\vactory_anchor\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use PHPUnit\Framework\Attributes\DataProvider;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * A node that still references a deleted paragraph (Redmine #73648).
 *
 * AnchorMenuTrait::getNodeParagraphs() called hasTranslation() on the result
 * of Paragraph::load() without checking it: a paragraph deleted while the
 * node kept its reference made the page with the anchor menu fail. The
 * missing paragraph must be skipped, the other anchors kept.
 *
 * The page is requested with the anchor menu block placed, as on a site.
 *
 * @group vactory_anchor
 */
class AnchorMenuMissingParagraphTest extends ExistingSiteBase {

  /**
   * Nodes created by the test, deleted in tearDown().
   *
   * @var int[]
   */
  protected array $nodeIds = [];

  /**
   * Block IDs created by the test, deleted in tearDown().
   *
   * @var string[]
   */
  protected array $blockIds = [];

  /**
   * Whether the test installed vactory_anchor (not enabled by the profile).
   *
   * @var bool
   */
  protected bool $anchorInstalled = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('vactory_anchor')) {
      \Drupal::service('module_installer')->install(['vactory_anchor']);
      $this->anchorInstalled = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->nodeIds as $nid) {
      if ($node = Node::load($nid)) {
        $node->delete();
      }
    }
    $storage = \Drupal::entityTypeManager()->getStorage('block');
    $storage->resetCache();
    foreach ($storage->loadMultiple($this->blockIds) as $block) {
      $block->delete();
    }
    if ($this->anchorInstalled) {
      \Drupal::service('module_installer')->uninstall(['vactory_anchor']);
    }
    parent::tearDown();
  }

  /**
   * Data provider: the anchor menu blocks of the module.
   *
   * @return array
   *   Block plugin IDs.
   */
  public static function anchorBlocks(): array {
    return [
      'anchor menu' => ['anchor_block'],
      'anchor menu dropdown' => ['anchor_drop_block'],
    ];
  }

  /**
   * The page renders, without the anchor of the deleted paragraph.
   *
   * @dataProvider anchorBlocks
   */
  #[DataProvider('anchorBlocks')]
  public function testDeletedParagraphIsSkipped(string $plugin_id): void {
    $suffix = strtolower($this->randomMachineName());
    $kept = $this->createAnchorParagraph('kept-' . $suffix);
    $this->markEntityForCleanup($kept);
    $deleted = $this->createAnchorParagraph('deleted-' . $suffix);

    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Anchor page ' . $suffix,
      'status' => 1,
      // The editorial workflow of the profile applies to this type.
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $kept->id(),
          'target_revision_id' => $kept->getRevisionId(),
        ],
        [
          'target_id' => $deleted->id(),
          'target_revision_id' => $deleted->getRevisionId(),
        ],
      ],
    ]);
    $node->save();
    $this->nodeIds[] = $node->id();

    // The paragraph is deleted, the node keeps its reference.
    $deleted->delete();
    $node = Node::load($node->id());
    $this->assertCount(2, $node->get('field_vactory_paragraphs'));
    $this->assertNull(Paragraph::load($deleted->id()));

    $block_id = 'anchor_73648_' . $suffix;
    $this->blockIds[] = $block_id;
    Block::create([
      'id' => $block_id,
      'plugin' => $plugin_id,
      'theme' => \Drupal::config('system.theme')->get('default'),
      'region' => 'content',
      'weight' => -100,
    ])->save();

    $this->drupalGet($node->toUrl());

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('href="#kept-' . $suffix . '"');
    $this->assertSession()->responseNotContains('#deleted-' . $suffix);
  }

  /**
   * Creates a paragraph shown in the anchor menu.
   *
   * @param string $identifier
   *   The anchor identifier.
   *
   * @return \Drupal\paragraphs\Entity\Paragraph
   *   The saved paragraph.
   */
  protected function createAnchorParagraph(string $identifier): Paragraph {
    $paragraph = Paragraph::create([
      'type' => 'vactory_paragraph_block',
      'field_titre_ancre' => 'Title ' . $identifier,
      'field_vactory_flag_2' => 1,
      'paragraph_identifier' => $identifier,
    ]);
    $paragraph->save();
    return $paragraph;
  }

}
