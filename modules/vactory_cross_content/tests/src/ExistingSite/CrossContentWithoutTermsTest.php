<?php

namespace Drupal\Tests\vactory_cross_content\ExistingSite;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\node\NodeTypeInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\VocabularyInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Cross content of nodes with or without terms, on a type with terms.
 *
 * The block view filters the nodes by the terms of the current node. When the
 * view has fewer results than wanted, vactory_cross_content completes it with
 * other nodes of the type.
 *
 * @group vactory_cross_content
 */
class CrossContentWithoutTermsTest extends ExistingSiteBase {

  /**
   * The content type under test.
   *
   * @var \Drupal\node\NodeTypeInterface
   */
  protected NodeTypeInterface $type;

  /**
   * The vocabulary of the field of terms of the type.
   *
   * @var \Drupal\taxonomy\VocabularyInterface
   */
  protected VocabularyInterface $vocabulary;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $suffix = strtolower($this->randomMachineName(6));
    $this->vocabulary = Vocabulary::create([
      'vid' => 'vcc_' . $suffix,
      'name' => 'VCC ' . $suffix,
    ]);
    $this->vocabulary->save();
    $this->markEntityForCleanup($this->vocabulary);

    $this->type = NodeType::create([
      'type' => 'vcc_' . $suffix,
      'name' => 'VCC ' . $suffix,
    ]);
    $this->type->save();
    $this->markEntityForCleanup($this->type);

    $storage = FieldStorageConfig::create([
      'field_name' => $this->termField(),
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ]);
    // Deleting the node type deletes its field, then this storage.
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $this->type->id(),
      'settings' => [
        'handler_settings' => [
          'target_bundles' => [$this->vocabulary->id() => $this->vocabulary->id()],
        ],
      ],
    ])->save();

    $this->type->setThirdPartySetting('vactory_cross_content', 'enabling', 1);
    $this->type->setThirdPartySetting('vactory_cross_content', 'taxonomy_field', $this->termField());
    $this->type->setThirdPartySetting('vactory_cross_content', 'nombre_elements', 3);
    $this->type->save();
  }

  /**
   * The cross content view of a node without terms is completed, no error.
   *
   * The view keeps its term filter with an empty list: an empty "NOT IN" made
   * the page answer 500 (Redmine #72014).
   */
  public function testNodeWithoutTermsIsCompleted(): void {
    // The current node and two others: the view has 2 results for 3 wanted,
    // so it is completed; the only node left is the current one.
    $current = $this->createTypeNode('VCC current');
    $others = [
      $this->createTypeNode('VCC other 1')->id(),
      $this->createTypeNode('VCC other 2')->id(),
    ];

    $nids = $this->crossContentNids($current);
    // The two others, once each; never the current node.
    $this->assertSame(self::sorted(...$others), $nids);
    $this->assertNotContains((int) $current->id(), $nids);
  }

  /**
   * The completion of a node with terms has the nodes without terms.
   *
   * A "NOT IN" on the field of terms left them out (Redmine #72277).
   */
  public function testCompletedWithNodesWithoutTerms(): void {
    $term = $this->createTerm($this->vocabulary);
    $current = $this->createTypeNode('VCC current', $term->id());
    $sharing = $this->createTypeNode('VCC sharing', $term->id())->id();
    $without_terms = $this->createTypeNode('VCC without terms')->id();

    $this->assertSame(self::sorted($sharing, $without_terms), $this->crossContentNids($current));
  }

  /**
   * The name of the field of terms of the type.
   */
  protected function termField(): string {
    return 'field_' . $this->vocabulary->id();
  }

  /**
   * Creates a published node of the type, with a term or without.
   */
  protected function createTypeNode(string $title, int|string|null $tid = NULL): NodeInterface {
    return $this->createNode([
      'type' => $this->type->id(),
      'title' => $title,
      'status' => 1,
      $this->termField() => $tid ? [$tid] : [],
    ]);
  }

  /**
   * The sorted node ids of the cross content view of a node.
   */
  protected function crossContentNids(NodeInterface $node): array {
    $view = \Drupal::service('vactory_cross_content.manager')->getCrossContentView($this->type, $node, [
      'view_mode' => 'default',
      'view_options' => ['default_options' => []],
      'display_mode' => 'teaser',
      'nombre_elements' => 3,
    ]);
    $this->assertIsObject($view);
    $view->execute();

    $nids = array_map(
      static fn($row) => (int) (isset($row->_entity) ? $row->_entity->id() : $row->nid),
      $view->result
    );
    return self::sorted(...$nids);
  }

  /**
   * Sorted node ids, as integers.
   */
  protected static function sorted(int|string ...$nids): array {
    $nids = array_map('intval', $nids);
    sort($nids);
    return $nids;
  }

}
