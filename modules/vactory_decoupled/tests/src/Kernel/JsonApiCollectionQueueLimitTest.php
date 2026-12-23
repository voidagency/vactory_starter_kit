<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\entityqueue\Entity\EntityQueue;
use Drupal\entityqueue\Entity\EntitySubqueue;
use Drupal\vactory_decoupled\EventSubscriber\FinishResponseSubscriber;
use Drupal\vactory_decoupled\JsonApiClient;
use Drupal\vactory_decoupled\JsonApiGenerator;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;

/**
 * The limit of a JSON:API collection with a queue, and the hook.
 *
 * Characterization (Redmine #73188): with a queue, "page[limit]" of the widget
 * is removed from the filters before hook_json_api_collection_alter(), then
 * applied after the sort by the queue. A "page[limit]" set by the hook goes to
 * JSON:API: it cuts the list before the sort by the queue. The response read
 * by the fronts is kept as is: these tests freeze it.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiCollectionQueueLimitTest extends KernelTestBase {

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
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    // The subscriber of vactory_decoupled (not enabled here, for its
    // dependencies) gives the cacheability of the sub-request to the client.
    $container->register('vactory_decoupled.finish_response_subscriber', FinishResponseSubscriber::class)
      ->setArguments([
        new Reference('language_manager'),
        new Reference('config.factory'),
        new Reference('page_cache_request_policy'),
        new Reference('page_cache_response_policy'),
        new Reference('cache_contexts_manager'),
        FALSE,
      ])
      ->addTag('event_subscriber');
  }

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
    // Users 1 (current user) to 8.
    $this->setUpCurrentUser([], ['access user profiles']);
    for ($i = 2; $i <= 8; $i++) {
      $this->createUser([], 'user' . $i);
    }
    EntityQueue::create([
      'id' => 'featured',
      'label' => 'Featured',
      'handler' => 'simple',
      'entity_settings' => ['target_type' => 'user'],
    ])->save();
    $subqueue = EntitySubqueue::load('featured');
    // Queue order differs from the default order of JSON:API.
    $subqueue->set('items', [['target_id' => 7], ['target_id' => 4]]);
    $subqueue->save();
  }

  /**
   * The limit of the widget applies after the sort by the queue.
   */
  public function testWidgetLimitAfterQueueOrder(): void {
    $result = $this->fetch(['page[limit]=1']);

    $this->assertSame([7], $this->uids($result));
    $this->assertArrayNotHasKey('page', $result['filters']);
  }

  /**
   * The hook does not receive the limit of the widget.
   */
  public function testHookDoesNotReceiveWidgetLimit(): void {
    $this->fetch(['page[limit]=1']);

    $received = $this->container->get('state')->get('vactory_decoupled_collection_context_test.filters');
    $this->assertNotContains('page[limit]', $received);
    $this->assertContains('filter[_subqueue][condition][operator]', $received);
  }

  /**
   * A limit set by the hook cuts the list before the sort by the queue.
   *
   * Frozen: JSON:API returns the first item in its own order (4), not the
   * first item of the queue (7).
   */
  public function testHookLimitCutsBeforeQueueOrder(): void {
    $this->container->get('state')->set('vactory_decoupled_collection_context_test.add', ['page[limit]' => '1']);

    $result = $this->fetch([]);

    $this->assertSame([4], $this->uids($result));
    $this->assertSame(['limit' => '1'], $result['filters']['page']);
  }

  /**
   * Fetches the collection of users with the queue.
   */
  protected function fetch(array $filters): array {
    return $this->generator()->fetch([
      'id' => 'users_list',
      'resource' => 'user--user',
      'filters' => $filters,
      'entity_queue' => 'featured',
      'entity_queue_field_id' => 'drupal_internal__uid',
    ]);
  }

  /**
   * The user ids of the collection, in order.
   */
  protected function uids(array $result): array {
    return array_map(static fn($item) => (int) $item->attributes->drupal_internal__uid, $result['data']->data);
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
