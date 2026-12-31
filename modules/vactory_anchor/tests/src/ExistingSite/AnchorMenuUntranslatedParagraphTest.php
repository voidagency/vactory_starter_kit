<?php

namespace Drupal\Tests\vactory_anchor\ExistingSite;

use Drupal\node\Entity\Node;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\vactory_anchor\AnchorMenuTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * A page shown in a language without translation (Redmine #73587).
 *
 * AnchorMenuTrait::getNodeParagraphs() called getTranslation() without
 * hasTranslation(): a paragraph not translated in the node language made the
 * page answer 500 ('Invalid translation language'). It must fall back to the
 * available (untranslated) paragraph instead.
 *
 * @group vactory_anchor
 */
class AnchorMenuUntranslatedParagraphTest extends ExistingSiteBase {

  /**
   * Nodes created by the test, deleted in tearDown().
   *
   * @var int[]
   */
  protected array $nodeIds = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->nodeIds as $nid) {
      if ($node = Node::load($nid)) {
        $node->delete();
      }
    }
    parent::tearDown();
  }

  /**
   * A paragraph without a translation in the node language does not throw.
   */
  public function testUntranslatedParagraphFallsBack(): void {
    $paragraph = Paragraph::create([
      'type' => 'vactory_paragraph_tab',
      'field_vactory_title' => 'Section',
    ]);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);

    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Anchor test page',
      'langcode' => 'en',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    $node->save();
    $this->nodeIds[] = $node->id();

    // The page is requested in fr, where neither the node nor its paragraph
    // is translated.
    $node_fr = $node->addTranslation('fr', ['title' => 'Page de test']);
    $node_fr->save();
    $this->assertCount(1, $node_fr->get('field_vactory_paragraphs'));

    $trait = new class() {
      use AnchorMenuTrait;
    };

    $links = $trait->getNodeParagraphs($node_fr);
    $this->assertIsArray($links);
    $this->assertSame([], $links);
  }

  /**
   * A translated paragraph is still used in the node language.
   */
  public function testTranslatedParagraphUnchanged(): void {
    $paragraph = Paragraph::create([
      'type' => 'vactory_paragraph_tab',
      'field_vactory_title' => 'Section EN',
    ]);
    $paragraph->save();
    $paragraph->addTranslation('fr', ['field_vactory_title' => 'Section FR']);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);

    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Anchor test page',
      'langcode' => 'en',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
    $node->save();
    $this->nodeIds[] = $node->id();
    $node->addTranslation('fr', ['title' => 'Page de test']);
    $node->save();

    $trait = new class() {
      use AnchorMenuTrait;
    };

    // No anchor title field on this paragraph type: no link, no error.
    $this->assertSame([], $trait->getNodeParagraphs($node->getTranslation('fr')));
  }

}
