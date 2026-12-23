<?php

namespace Drupal\Tests\vactory_dynamic_field_last_nodes\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\entityqueue\Entity\EntitySubqueue;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The "last nodes" widget in queue mode, on a site with entityqueue.
 *
 * The node query also ran in queue mode, without any condition, and all the
 * visible nodes were added to the queue items (Redmine #73187).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class LastNodesEntityqueueTest extends KernelTestBase {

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
    'node',
    'entityqueue',
    'vactory_dynamic_field_last_nodes',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('entity_subqueue');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * A widget in queue mode lists the items of the queue, in queue order.
   */
  public function testRenderWithQueue(): void {
    $ids = [];
    foreach (['First', 'Second', 'Third'] as $title) {
      $node = Node::create(['type' => 'news', 'title' => $title]);
      $node->save();
      $ids[] = (int) $node->id();
    }
    EntityQueue::create([
      'id' => 'featured',
      'label' => 'Featured',
      'handler' => 'simple',
      'entity_settings' => ['target_type' => 'node'],
    ])->save();
    $subqueue = EntitySubqueue::load('featured');
    $subqueue->set('items', [['target_id' => $ids[1]], ['target_id' => $ids[0]]]);
    $subqueue->save();

    $content = [
      'components' => [
        [
          'key' => 'last_nodes_listing',
          'content_type_or_entity_queue' => 1,
          'group_content_type' => ['content_type' => 'news'],
          'group_entity_queue' => ['entity_queue' => 'featured'],
        ],
      ],
    ];
    // As the formatter of the dynamic field does.
    $this->container->get('module_handler')->alter('dynamic_field_content', $content);

    $node_ids = array_map('intval', $content['components'][0]['node_ids']);
    // The queue items only, in queue order.
    $this->assertSame([$ids[1], $ids[0]], $node_ids);
  }

  /**
   * Enabling the module enables the modules its code needs.
   *
   * Its plugin extends a class of vactory_dynamic_field and its hook queries
   * nodes: both were missing from its dependencies (Redmine #73187).
   */
  public function testDependencies(): void {
    $requires = $this->container->get('extension.list.module')->get('vactory_dynamic_field_last_nodes')->requires;

    $this->assertArrayHasKey('vactory_dynamic_field', $requires);
    $this->assertArrayHasKey('node', $requires);
  }

}
