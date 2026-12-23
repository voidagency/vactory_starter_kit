<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\entityqueue\Entity\EntitySubqueue;
use Drupal\vactory_decoupled\Element\JsonApiCollectionElement;
use Drupal\vactory_decoupled\JsonApiClient;
use Drupal\vactory_decoupled\JsonApiGenerator;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A JSON:API collection on a site with entityqueue.
 *
 * The queue of the widget filters the collection, as before. A stored queue
 * that no longer exists is not used, instead of an error (Redmine #73185).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiCollectionEntityqueueTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'taxonomy',
    'file',
    'serialization',
    'jsonapi',
    'entityqueue',
    'vactory_decoupled_collection_context_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installEntitySchema('entity_subqueue');
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->container->get('router.builder')->rebuild();
    EntityQueue::create([
      'id' => 'featured',
      'label' => 'Featured',
      'handler' => 'simple',
      'entity_settings' => ['target_type' => 'user'],
    ])->save();
    $subqueue = EntitySubqueue::load('featured');
    $subqueue->set('items', [['target_id' => 7], ['target_id' => 4]]);
    $subqueue->save();
  }

  /**
   * The popin of the widget offers the queues.
   */
  public function testElementOffersQueues(): void {
    $element = [
      '#parents' => ['collection'],
      '#default_value' => ['entity_queue' => 'featured'],
    ];
    $form = [];
    $element = JsonApiCollectionElement::processElement($element, new FormState(), $form);

    $this->assertTrue($element['entity_queue']['#access'] ?? TRUE);
    $this->assertSame(['featured' => 'Featured'], $element['entity_queue']['#options']);
    $this->assertTrue($element['entity_queue_field_id']['#access'] ?? TRUE);
  }

  /**
   * The stored queue filters the collection.
   */
  public function testGeneratorFiltersByQueue(): void {
    $result = $this->generator()->fetch([
      'resource' => 'node--news',
      'filters' => ['page[limit]=3'],
      'entity_queue' => 'featured',
      'entity_queue_field_id' => 'drupal_internal__nid',
    ]);

    $this->assertSame([
      '_subqueue' => [
        'condition' => [
          'path' => 'drupal_internal__nid',
          'operator' => 'IN',
          'value' => ['1' => '7', '2' => '4'],
        ],
      ],
    ], $result['filters']['filter']);
    $this->assertArrayNotHasKey('page', $result['filters']);
  }

  /**
   * The hook receives the id of the widget in its context.
   *
   * With a queue, the loop over the queue items overwrote the id of the
   * widget, and the hook received the last item id (Redmine #73187).
   */
  public function testHookContextIdWithQueue(): void {
    $this->generator()->fetch([
      'id' => 'news_list',
      'resource' => 'node--news',
      'filters' => ['page[limit]=3'],
      'entity_queue' => 'featured',
      'entity_queue_field_id' => 'drupal_internal__nid',
    ]);

    $this->assertSame('news_list', $this->container->get('state')->get('vactory_decoupled_collection_context_test.id'));
  }

  /**
   * A stored queue that no longer exists is not used.
   */
  public function testGeneratorWithMissingQueue(): void {
    $result = $this->generator()->fetch([
      'resource' => 'node--news',
      'filters' => ['page[limit]=3'],
      'entity_queue' => 'removed',
      'entity_queue_field_id' => 'drupal_internal__nid',
    ]);

    $this->assertSame(['page' => ['limit' => '3']], $result['filters']);
  }

  /**
   * Builds the generator with the services of the site.
   */
  protected function generator(): JsonApiGenerator {
    $client = new JsonApiClient(
      $this->container->get('http_kernel'),
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $this->container->get('request_stack'),
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
    return new JsonApiGenerator(
      $client,
      $this->container->get('entity_type.manager'),
      $this->container->get('entity.repository'),
      $this->container->get('token'),
      $this->container->get('module_handler'),
      $this->container->get('current_route_match'),
    );
  }

}
