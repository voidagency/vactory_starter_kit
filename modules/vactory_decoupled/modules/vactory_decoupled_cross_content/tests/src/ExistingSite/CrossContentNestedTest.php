<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

/**
 * Cross content widgets inside the nodes of a cross content collection.
 *
 * The collection of the widget lists nodes whose own fields carry the same
 * widget: the block placed for the content type, read in internal_blocks, or
 * a paragraph included by the filters of the widget. Without q[entity_id],
 * the nested widget used to take the node of the main request, so it
 * computed the same collection again, endlessly (Redmine #72445). Requests
 * go through the JSON:API resource of the node, as the front reads it.
 *
 * @group vactory_decoupled
 */
class CrossContentNestedTest extends CrossContentTestBase {

  /**
   * Filters of the widget: every field of the nodes, or with an include.
   *
   * @var string[]
   */
  protected array $filters = [];

  /**
   * {@inheritdoc}
   */
  protected function defaultValue(): array {
    return [
      'resource' => 'node--' . $this->bundle,
      'filters' => $this->filters,
    ];
  }

  /**
   * The block of the type, in each listed node too: no loop, no mix.
   *
   * The widget lists every field of the nodes, internal_blocks included:
   * each listed node carries the block. The collection of each node is the
   * one computed at the top level; the nested ones are empty. Node A, then
   * node B, then each again, warm: what is cached for a node in the
   * collection of another one is not served to its own page.
   */
  public function testBlockInListedNodes(): void {
    $block_id = $this->placeCrossContentBlock();
    $a = self::node($this->current);
    $b = self::node($this->others[0]);

    $expected_a = $this->others;
    $expected_b = self::sorted($this->current, $this->others[1]);
    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame($expected_a, $this->blockNids($a, $block_id), "A, $pass");
      $this->assertSame([[], []], $this->nestedBlockNids($block_id), "Nested in A, $pass");
      $this->assertSame($expected_b, $this->blockNids($b, $block_id), "B, $pass");
      $this->assertSame([[], []], $this->nestedBlockNids($block_id), "Nested in B, $pass");
    }
  }

  /**
   * A paragraph included by the widget, in each listed node: no loop.
   *
   * The filters of the widget include the paragraphs of the listed nodes,
   * which carry the widget too.
   */
  public function testParagraphIncludedInListedNodes(): void {
    $this->filters = [
      'fields[node--' . $this->bundle . ']=drupal_internal__nid,title,field_vactory_paragraphs',
      'include=field_vactory_paragraphs',
    ];
    $a = self::node($this->current);
    $b = self::node($this->others[0]);
    $paragraph_a = $this->addCrossContentParagraph($a);
    $paragraph_b = $this->addCrossContentParagraph($b);
    $this->addCrossContentParagraph(self::node($this->others[1]));

    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame($this->others, $this->resourceNids($a, $this->langcode(), [], $paragraph_a), "A, $pass");
      $this->assertSame(self::sorted($this->current, $this->others[1]), $this->resourceNids($b, $this->langcode(), [], $paragraph_b), "B, $pass");
    }
  }

  /**
   * The collections of the block in the nodes listed by the last response.
   *
   * @param string $block_id
   *   The id of the block.
   *
   * @return array
   *   For each listed node, the sorted node ids of its nested collection.
   */
  private function nestedBlockNids(string $block_id): array {
    $json = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $blocks = array_column($json['data']['attributes']['internal_blocks'] ?? [], NULL, 'id');
    $widget_data = json_decode($blocks[$block_id]['content']['widget_data'] ?? '', TRUE);
    $nested = [];
    foreach ($widget_data['components'][0]['collection']['data']['data'] ?? [] as $item) {
      $item_blocks = array_column($item['attributes']['internal_blocks'] ?? [], NULL, 'id');
      $this->assertArrayHasKey($block_id, $item_blocks, 'Block in the listed node.');
      $nested[] = $this->collectionNids($item_blocks[$block_id]['content']);
    }
    return $nested;
  }

}
