<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\taxonomy\TermInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * A content type with cross content by shared terms, and three nodes.
 *
 * The three nodes share a term, in the current language: the current node
 * and two others. The cross content widget of the type lists the nodes that
 * share the terms of the node it relates to, three at most.
 */
abstract class CrossContentTestBase extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_cross_content',
    'vactory_decoupled_cross_content',
  ];

  /**
   * The content type under test.
   *
   * @var string
   */
  protected string $bundle;

  /**
   * The term shared by the nodes of the type.
   *
   * @var \Drupal\taxonomy\TermInterface
   */
  protected TermInterface $term;

  /**
   * The node the widget relates to in the simple cases.
   *
   * @var int
   */
  protected int $current;

  /**
   * The other nodes of the type, sorted.
   *
   * @var int[]
   */
  protected array $others = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $suffix = strtolower($this->randomMachineName(6));
    $this->bundle = 'vdcc_' . $suffix;

    $vocabulary = Vocabulary::create([
      'vid' => $this->bundle,
      'name' => 'VDCC ' . $suffix,
    ]);
    $vocabulary->save();
    $this->markEntityForCleanup($vocabulary);

    $type = NodeType::create([
      'type' => $this->bundle,
      'name' => 'VDCC ' . $suffix,
    ]);
    $type->save();
    $this->markEntityForCleanup($type);

    $storage = FieldStorageConfig::create([
      'field_name' => 'field_' . $this->bundle,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ]);
    // Deleting the node type deletes its fields, then this storage.
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $this->bundle,
      'settings' => [
        'handler_settings' => [
          'target_bundles' => [$vocabulary->id() => $vocabulary->id()],
        ],
      ],
    ])->save();
    // Created by the node type form when cross content is enabled; it creates
    // the default displays of the type when missing (Redmine #72174).
    \Drupal::service('vactory')->createVccField($this->bundle, 'field_contenu_lie');
    // Paragraphs of the page, where the front reads the widget.
    FieldConfig::create([
      'field_storage' => FieldStorageConfig::loadByName('node', 'field_vactory_paragraphs'),
      'bundle' => $this->bundle,
      'settings' => [
        'handler' => 'default:paragraph',
        'handler_settings' => [
          'target_bundles' => ['vactory_component' => 'vactory_component'],
        ],
      ],
    ])->save();

    $type->setThirdPartySetting('vactory_cross_content', 'enabling', 1);
    $type->setThirdPartySetting('vactory_cross_content', 'taxonomy_field', 'field_' . $this->bundle);
    $type->setThirdPartySetting('vactory_cross_content', 'nombre_elements', 3);
    $type->save();
    // JSON:API routes of the new type, read by the widget.
    \Drupal::service('router.builder')->rebuild();

    // Three nodes sharing a term, in the current language, as on a page.
    $this->term = $this->createTerm($vocabulary);
    $this->current = (int) $this->createRelatedNode('VDCC current')->id();
    foreach (['VDCC other 1', 'VDCC other 2'] as $title) {
      $this->others[] = (int) $this->createRelatedNode($title)->id();
    }
    sort($this->others);
  }

  /**
   * Creates a node of the type with the shared term.
   *
   * @param string $title
   *   The title.
   * @param array $values
   *   Other values, the published status and current language by default.
   */
  protected function createRelatedNode(string $title, array $values = []): NodeInterface {
    return $this->createNode($values + [
      'type' => $this->bundle,
      'title' => $title,
      'status' => 1,
      'langcode' => \Drupal::languageManager()->getCurrentLanguage()->getId(),
      'field_' . $this->bundle => $this->term->id(),
    ]);
  }

  /**
   * The default value of the cross content field.
   */
  protected function defaultValue(): array {
    return [
      'resource' => 'node--' . $this->bundle,
      'filters' => ['fields[node--' . $this->bundle . ']=drupal_internal__nid,title'],
    ];
  }

  /**
   * A volatile dynamic field with the cross content collection.
   *
   * @return array
   *   The value of a dynamic field (widget_id, widget_data) using it.
   */
  protected function crossContentComponent(): array {
    $widget = [
      'name' => 'VDCC cross content',
      'multiple' => FALSE,
      'enabled' => TRUE,
      'fields' => [
        'collection' => [
          'type' => 'json_api_cross_content',
          'label' => 'JSON:API',
          'options' => ['#default_value' => $this->defaultValue()],
        ],
      ],
    ];
    return [
      'widget_id' => $this->createVolatileDf($widget, $this->bundle),
      'widget_data' => json_encode([['collection' => $this->defaultValue()]]),
    ];
  }

  /**
   * Adds a cross content paragraph to a node, as on a page.
   */
  protected function addCrossContentParagraph(NodeInterface $node): ParagraphInterface {
    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => $this->crossContentComponent(),
    ]);
    $node->set('field_vactory_paragraphs', $paragraph)->save();
    return $paragraph;
  }

  /**
   * The sorted node ids of the cross content paragraph in a node resource.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node of the resource.
   * @param string $langcode
   *   The language prefix of the path.
   * @param array $query
   *   The query, include of the paragraphs added.
   * @param \Drupal\paragraphs\ParagraphInterface|null $paragraph
   *   The included paragraph to read, the first one by default.
   */
  protected function resourceNids(NodeInterface $node, string $langcode, array $query = [], ?ParagraphInterface $paragraph = NULL): array {
    $query += ['include' => 'field_vactory_paragraphs'];
    $json = $this->fetchNodeJsonApi($node, $langcode, 200, $query);
    $included = array_values(array_filter(
      $json['included'] ?? [],
      static fn($item) => !$paragraph || $item['id'] === $paragraph->uuid()
    ));
    return $this->collectionNids($included[0]['attributes']['field_vactory_component'] ?? []);
  }

  /**
   * The sorted node ids of the collection of a formatted dynamic field.
   *
   * @param array $component
   *   The dynamic field value of a JSON:API response: widget_data holds the
   *   formatted components.
   */
  protected function collectionNids(array $component): array {
    $widget_data = json_decode($component['widget_data'] ?? '', TRUE);
    $nids = array_map(
      static fn($item) => (int) $item['attributes']['drupal_internal__nid'],
      $widget_data['components'][0]['collection']['data']['data'] ?? []
    );
    sort($nids);
    return $nids;
  }

  /**
   * Sorted node ids.
   */
  protected static function sorted(int ...$nids): array {
    sort($nids);
    return $nids;
  }

  /**
   * Loads a node, fresh from the storage.
   */
  protected static function node(int $nid): NodeInterface {
    return Node::load($nid);
  }

  /**
   * Places a block with the cross content widget for the content type.
   *
   * @return string
   *   The id of the block.
   */
  protected function placeCrossContentBlock(): string {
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
  protected function blockNids(NodeInterface $node, string $block_id, array $query = []): array {
    $json = $this->fetchNodeJsonApi($node, $this->langcode(), 200, $query);
    $blocks = array_column($json['data']['attributes']['internal_blocks'] ?? [], NULL, 'id');
    $this->assertArrayHasKey($block_id, $blocks, 'Block in internal_blocks.');
    return $this->collectionNids($blocks[$block_id]['content']);
  }

  /**
   * The language of the nodes of the base class.
   */
  protected function langcode(): string {
    return self::node($this->current)->language()->getId();
  }

}
