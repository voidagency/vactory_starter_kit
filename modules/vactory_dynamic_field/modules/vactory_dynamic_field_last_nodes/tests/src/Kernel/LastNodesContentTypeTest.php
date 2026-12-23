<?php

namespace Drupal\Tests\vactory_dynamic_field_last_nodes\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\entityqueue\Entity\EntitySubqueue;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The nodes listed by the "last nodes" widget (Redmine #73188).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class LastNodesContentTypeTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'language',
    'node',
    'entityqueue',
    'vactory_dynamic_field_last_nodes',
  ];

  /**
   * News in the current language (en), oldest first.
   *
   * @var int[]
   */
  protected array $news = [];

  /**
   * A news in another language (fr), the most recent.
   */
  protected int $frenchNews;

  /**
   * An article, the most recent node of the site.
   */
  protected int $article;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('entity_subqueue');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->setUpCurrentUser([], ['access content']);

    // Creation dates not in id order.
    foreach ([300, 100, 400, 200] as $created) {
      $this->news[] = $this->createNode('news', 'en', $created);
    }
    $this->frenchNews = $this->createNode('news', 'fr', 500);
    $this->article = $this->createNode('article', 'en', 600);
  }

  /**
   * With a taxonomy field: current language, latest first, limit.
   *
   * Unchanged by the fix.
   */
  public function testContentTypeWithTaxonomyField(): void {
    $node_ids = $this->nodeIds([
      'content_type_or_entity_queue' => 0,
      'group_content_type' => ['content_type' => 'news', 'total_items_to_show' => 2],
      'group_taxonomy' => ['taxonomy_field_name' => 'field_tags', 'taxonomy_item' => []],
    ]);

    $this->assertSame([$this->news[2], $this->news[0]], $node_ids);
  }

  /**
   * Without a taxonomy field: same language, sort and limit.
   *
   * They applied only with a taxonomy field: the widget listed all the nodes
   * of the type, in all languages, unsorted and without limit.
   */
  public function testContentTypeWithoutTaxonomyField(): void {
    $node_ids = $this->nodeIds([
      'content_type_or_entity_queue' => 0,
      'group_content_type' => ['content_type' => 'news', 'total_items_to_show' => 2],
      'group_taxonomy' => ['taxonomy_field_name' => '', 'taxonomy_item' => []],
    ]);

    $this->assertSame([$this->news[2], $this->news[0]], $node_ids);
  }

  /**
   * Without a taxonomy field nor a number of items: 3 items.
   *
   * The default limit applied only with a taxonomy field.
   */
  public function testContentTypeDefaultLimit(): void {
    $node_ids = $this->nodeIds([
      'content_type_or_entity_queue' => 0,
      'group_content_type' => ['content_type' => 'news', 'total_items_to_show' => ''],
    ]);

    $this->assertSame([$this->news[2], $this->news[0], $this->news[3]], $node_ids);
  }

  /**
   * Queue mode without a content type: the queue items, in queue order.
   *
   * The queue was read only with a content type.
   */
  public function testQueueWithoutContentType(): void {
    EntityQueue::create([
      'id' => 'featured',
      'label' => 'Featured',
      'handler' => 'simple',
      'entity_settings' => ['target_type' => 'node'],
    ])->save();
    $subqueue = EntitySubqueue::load('featured');
    $subqueue->set('items', [['target_id' => $this->article], ['target_id' => $this->news[1]]]);
    $subqueue->save();

    $node_ids = $this->nodeIds([
      'content_type_or_entity_queue' => 1,
      'group_content_type' => ['content_type' => ''],
      'group_entity_queue' => ['entity_queue' => 'featured'],
    ]);

    $this->assertSame([$this->article, $this->news[1]], $node_ids);
  }

  /**
   * Creates a node.
   */
  protected function createNode(string $type, string $langcode, int $created): int {
    $node = Node::create([
      'type' => $type,
      'title' => $type . ' ' . $created,
      'langcode' => $langcode,
      'created' => $created,
    ]);
    $node->save();
    return (int) $node->id();
  }

  /**
   * The node ids the widget lists, as the formatter of the dynamic field does.
   *
   * The stored widget has all its groups, empty when not filled.
   */
  protected function nodeIds(array $component): array {
    $content = [
      'components' => [
        array_replace_recursive([
          'key' => 'last_nodes_listing',
          'content_type_or_entity_queue' => 0,
          'group_content_type' => ['content_type' => '', 'total_items_to_show' => ''],
          'group_taxonomy' => ['taxonomy_field_name' => '', 'taxonomy_item' => ''],
          'group_entity_queue' => ['entity_queue' => ''],
        ], $component),
      ],
    ];
    $this->container->get('module_handler')->alter('dynamic_field_content', $content);
    return array_map('intval', array_values($content['components'][0]['node_ids']));
  }

}
