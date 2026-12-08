<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Vocabulary;

/**
 * Cross content collections in the JSON:API resource of a node, over HTTP.
 *
 * As the front reads them: the resource of the node, without q[entity_id]
 * (the front never sends it), or with it on the /api path. The widget is in
 * a paragraph of the node, or in a block placed for the content type, read
 * in internal_blocks through a sub-request of JsonApiClient. Requests are
 * anonymous unless stated: the page cache, the dynamic page cache and the
 * JSON:API normalization cache are those of the site (Redmine #72271).
 *
 * @group vactory_decoupled
 */
class CrossContentResponseTest extends CrossContentTestBase {

  /**
   * The current node never appears in its own collection.
   *
   * With more room than nodes sharing its terms, the collection is completed
   * with nodes of the type with other terms, still without the current node.
   */
  public function testOwnNodeNeverListed(): void {
    $this->setTypeSetting('nombre_elements', 5);
    $term = $this->createTerm(Vocabulary::load($this->term->bundle()));
    $other = (int) $this->createRelatedNode('VDCC other term', ['field_' . $this->bundle => $term->id()])->id();
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $expected = self::sorted($other, ...$this->others);
    $this->assertSame($expected, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * The collection is completed with nodes of the type without any term.
   *
   * The nodes without terms were left out of the completion: a "NOT IN" on
   * the field of terms excludes a node without any value (Redmine #72277).
   */
  public function testCompletedWithNodesWithoutTerms(): void {
    $this->setTypeSetting('nombre_elements', 5);
    $without_terms = (int) $this->createNodeWithoutTerms('VDCC without terms')->id();
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $expected = self::sorted($without_terms, ...$this->others);
    $this->assertSame($expected, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * A node without terms lists the other nodes, with or without terms.
   *
   * No node shares its terms: the whole collection is the completion.
   */
  public function testNodeWithoutTermsListsAllOthers(): void {
    $this->setTypeSetting('nombre_elements', 5);
    $without_terms = (int) $this->createNodeWithoutTerms('VDCC without terms')->id();
    $page = $this->createNodeWithoutTerms('VDCC page without terms');
    $this->addCrossContentParagraph($page);

    $expected = self::sorted($this->current, $without_terms, ...$this->others);
    $this->assertSame($expected, $this->resourceNids($page, $this->langcode()));
  }

  /**
   * With the terms set on the type, the completion has nodes without terms.
   */
  public function testTypeTermsCompletedWithNodesWithoutTerms(): void {
    $this->setTypeSetting('taxonomy_field', 'none');
    $this->setTypeSetting('terms', [$this->term->id()]);
    $this->setTypeSetting('nombre_elements', 5);
    $without_terms = (int) $this->createNodeWithoutTerms('VDCC without terms')->id();
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $expected = self::sorted($without_terms, ...$this->others);
    $this->assertSame($expected, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * An unpublished node sharing the terms is not listed to an anonymous user.
   */
  public function testUnpublishedSharingTermsNotListed(): void {
    $this->createRelatedNode('VDCC unpublished', ['status' => 0]);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * An unpublished related content is not served to an anonymous user.
   *
   * An editor reads the page first: the collection computed for the editor,
   * with the unpublished node, must not be served from a cache to an
   * anonymous user.
   */
  public function testUnpublishedRelatedContentAfterEditor(): void {
    $unpublished = (int) $this->createRelatedNode('VDCC unpublished', ['status' => 0])->id();
    $current = self::node($this->current);
    $current->set('field_contenu_lie', $this->others[0] . ' ' . $unpublished)->save();
    $this->addCrossContentParagraph($current);

    $editor = $this->createUser(['access content', 'bypass node access']);
    $this->drupalLogin($editor);
    $this->assertSame(self::sorted($this->others[0], $unpublished), $this->resourceNids($current, $this->langcode()));
    $this->drupalLogout();

    $this->assertSame([$this->others[0]], $this->resourceNids($current, $this->langcode()));
  }

  /**
   * The collection of a page lists the nodes in the language of the page.
   *
   * A node without translation in the language is not listed; a translated
   * node is listed with its translation.
   */
  public function testCollectionInLanguageOfPage(): void {
    $language = $this->otherLanguage();
    $translated = self::node($this->others[0]);
    $translated->addTranslation($language, [
      'title' => 'VDCC other 1 ' . $language,
      'status' => 1,
    ])->save();
    $native = (int) $this->createRelatedNode('VDCC native ' . $language, ['langcode' => $language])->id();
    $page = $this->createRelatedNode('VDCC page ' . $language, ['langcode' => $language]);
    $this->addCrossContentParagraph($page);

    $json = $this->fetchNodeJsonApi($page, $language, 200, ['include' => 'field_vactory_paragraphs']);
    $widget_data = json_decode($json['included'][0]['attributes']['field_vactory_component']['widget_data'], TRUE);
    $titles = array_column(array_column($widget_data['components'][0]['collection']['data']['data'], 'attributes'), 'title', 'drupal_internal__nid');
    ksort($titles);

    $expected = [
      $this->others[0] => 'VDCC other 1 ' . $language,
      $native => 'VDCC native ' . $language,
    ];
    ksort($expected);
    $this->assertSame($expected, $titles);
  }

  /**
   * An unknown q[entity_id] falls back to the node of the route.
   */
  public function testUnknownEntityIdFallsBackToRoute(): void {
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $query = ['q' => ['entity_id' => '999999999']];
    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode(), $query));
  }

  /**
   * A list computed for q[entity_id] is not served to a request without it.
   *
   * The paragraph is read first with q[entity_id] of another visible node,
   * then without q: the second response lists the nodes of the route.
   */
  public function testEntityIdListNotServedWithoutQuery(): void {
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $query = ['q' => ['entity_id' => (string) $this->others[0]]];
    $with_query = $this->resourceNids($current, $this->langcode(), $query);
    $this->assertNotContains($this->others[0], $with_query);
    $this->assertContains($this->current, $with_query);
    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode()));
  }

  /**
   * A q[entity_id] of another type is the node the collection relates to.
   *
   * Current behavior: that node has no field of the cross content terms, so
   * the collection is not filtered and lists the nodes of the type of the
   * widget, the node of the route included.
   */
  public function testEntityIdOfOtherTypeIsUsed(): void {
    $plain = NodeType::create([
      'type' => $this->bundle . '_p',
      'name' => 'VDCC plain',
    ]);
    $plain->save();
    $this->markEntityForCleanup($plain);
    $other_type = $this->createNode([
      'type' => $plain->id(),
      'title' => 'VDCC plain',
      'status' => 1,
    ]);
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $query = ['q' => ['entity_id' => (string) $other_type->id()]];
    $expected = self::sorted($this->current, ...$this->others);
    $this->assertSame($expected, $this->resourceNids($current, $this->langcode(), $query));
  }

  /**
   * A q[entity_id] of an unpublished node does not reveal its contents.
   *
   * The related contents chosen on an unpublished node are not shown to a
   * user who cannot see the node: the node of the route is used instead.
   */
  public function testUnpublishedEntityIdNotUsed(): void {
    $unpublished = $this->createRelatedNode('VDCC unpublished', ['status' => 0]);
    $unpublished->set('field_contenu_lie', (string) $this->others[1])->save();
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $query = ['q' => ['entity_id' => (string) $unpublished->id()]];
    $this->assertSame($this->others, $this->resourceNids($current, $this->langcode(), $query));
  }

  /**
   * Without any other node, the collection is empty, without error.
   */
  public function testNoOtherNodeListsNothing(): void {
    foreach ($this->others as $nid) {
      self::node($nid)->setUnpublished()->save();
    }
    $current = self::node($this->current);
    $this->addCrossContentParagraph($current);

    $json = $this->fetchNodeJsonApi($current, $this->langcode(), 200, ['include' => 'field_vactory_paragraphs']);
    $widget_data = json_decode($json['included'][0]['attributes']['field_vactory_component']['widget_data'], TRUE);
    $collection = $widget_data['components'][0]['collection']['data'];
    $this->assertArrayNotHasKey('errors', $collection);
    $this->assertSame([], $collection['data']);
  }

  /**
   * A block of the content type, shared by its nodes: no mix between them.
   *
   * The block is read in internal_blocks through a sub-request, with the
   * node of the route in q[entity_id]. Its JSON:API normalization is cached
   * once for all the nodes: node A, then node B, then each again, warm.
   */
  public function testBlockOfContentTypeKeepsEachNode(): void {
    $block_id = $this->placeCrossContentBlock();
    $a = self::node($this->current);
    $b = self::node($this->others[0]);

    $expected_a = $this->others;
    $expected_b = self::sorted($this->current, $this->others[1]);
    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame($expected_a, $this->blockNids($a, $block_id), "A, $pass");
      $this->assertSame($expected_b, $this->blockNids($b, $block_id), "B, $pass");
    }
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
  }

  /**
   * The node of the route takes precedence in a block over q[entity_id].
   *
   * Current behavior: JsonApiClient replaces q[entity_id] by the node of the
   * route in the sub-request of the block. In a paragraph, q[entity_id]
   * takes precedence (CrossContentEntityIdTest).
   */
  public function testBlockIgnoresEntityIdOfRequest(): void {
    $block_id = $this->placeCrossContentBlock();
    $a = self::node($this->current);

    $query = ['q' => ['entity_id' => (string) $this->others[0]]];
    $this->assertSame($this->others, $this->blockNids($a, $block_id, $query));
  }

  /**
   * Two nodes with their paragraphs: each lists the other nodes, warm too.
   *
   * The response varies by q: a q[entity_id] is not served the collection
   * of the route, and the other way round.
   */
  public function testParagraphsOfTwoNodesDoNotMix(): void {
    $a = self::node($this->current);
    $b = self::node($this->others[0]);
    $this->addCrossContentParagraph($a);
    $this->addCrossContentParagraph($b);
    $query = ['q' => ['entity_id' => (string) $this->others[1]]];

    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame($this->others, $this->resourceNids($a, $this->langcode()), "A, $pass");
      $this->assertSame(self::sorted($this->current, $this->others[1]), $this->resourceNids($b, $this->langcode()), "B, $pass");
      $this->assertSame(self::sorted($this->current, $this->others[0]), $this->resourceNids($a, $this->langcode(), $query), "A with q, $pass");
    }
  }

  /**
   * The paragraph of A, included in the resource of B first, then read in A.
   *
   * Its JSON:API normalization is cached for the paragraph: the collection
   * computed in the resource of B must not be served in the resource of A.
   */
  public function testParagraphIncludedByAnotherNode(): void {
    $reference = 'field_' . $this->bundle . '_ref';
    $storage = FieldStorageConfig::create([
      'field_name' => $reference,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'node'],
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => $this->bundle])->save();
    // JSON:API relationship routes of the new field.
    \Drupal::service('router.builder')->rebuild();
    $a = self::node($this->current);
    $paragraph = $this->addCrossContentParagraph($a);
    $b = self::node($this->others[0]);
    $b->set($reference, $a)->save();

    // The same include for every node of the type, as a front does.
    $query = ['include' => 'field_vactory_paragraphs,' . $reference . '.field_vactory_paragraphs'];
    $this->resourceNids($b, $this->langcode(), $query, $paragraph);
    $this->assertSame($this->others, $this->resourceNids($a, $this->langcode(), $query, $paragraph));
  }

  /**
   * Places a block with the cross content widget for the content type.
   *
   * @return string
   *   The id of the block.
   */
  private function placeCrossContentBlock(): string {
    $content = BlockContent::create([
      'type' => 'vactory_block_component',
      'info' => 'VDCC ' . $this->bundle,
      'block_machine_name' => $this->bundle,
      'field_dynamic_block_components' => $this->crossContentComponent(),
    ]);
    $content->save();
    $this->markEntityForCleanup($content);
    $plugin = 'block_content:' . $content->uuid();
    $block = Block::create([
      'id' => $this->bundle,
      'theme' => \Drupal::config('system.theme')->get('default'),
      'region' => 'content',
      'plugin' => $plugin,
      'settings' => [
        'id' => $plugin,
        'label' => 'VDCC',
        'label_display' => FALSE,
        'provider' => 'block_content',
      ],
      'visibility' => [
        'entity_bundle:node' => [
          'id' => 'entity_bundle:node',
          'bundles' => [$this->bundle => $this->bundle],
          'negate' => FALSE,
          'context_mapping' => ['node' => '@node.node_route_context:node'],
        ],
      ],
    ]);
    $block->save();
    $this->markEntityForCleanup($block);
    return $block->id();
  }

  /**
   * The sorted node ids of the cross content block in a node resource.
   */
  private function blockNids(NodeInterface $node, string $block_id, array $query = []): array {
    $json = $this->fetchNodeJsonApi($node, $this->langcode(), 200, $query);
    $blocks = array_column($json['data']['attributes']['internal_blocks'] ?? [], NULL, 'id');
    $this->assertArrayHasKey($block_id, $blocks, 'Block in internal_blocks.');
    return $this->collectionNids($blocks[$block_id]['content']);
  }

  /**
   * Creates a published node of the type without any term.
   */
  private function createNodeWithoutTerms(string $title): NodeInterface {
    return $this->createRelatedNode($title, ['field_' . $this->bundle => []]);
  }

  /**
   * Sets a cross content setting of the content type.
   */
  private function setTypeSetting(string $key, mixed $value): void {
    NodeType::load($this->bundle)->setThirdPartySetting('vactory_cross_content', $key, $value)->save();
  }

  /**
   * The language of the nodes of the base class.
   */
  private function langcode(): string {
    return self::node($this->current)->language()->getId();
  }

  /**
   * A language of the site other than the current one.
   */
  private function otherLanguage(): string {
    $languages = array_keys(\Drupal::languageManager()->getLanguages());
    $other = array_values(array_diff($languages, [$this->langcode()]));
    if (!$other) {
      $this->markTestSkipped('The site has a single language.');
    }
    return in_array('fr', $other, TRUE) ? 'fr' : $other[0];
  }

}
