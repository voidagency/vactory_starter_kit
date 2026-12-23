<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_decoupled\Element\JsonApiCollectionElement;
use Drupal\vactory_decoupled\JsonApiClient;
use Drupal\vactory_decoupled\JsonApiGenerator;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A JSON:API collection works on a site without entityqueue.
 *
 * Entityqueue is not a dependency of vactory_decoupled. The element
 * "json_api_collection" listed the queues and the generator loaded the stored
 * subqueue without checking the module: on a site without it, the popin of the
 * widget and the page failed (Redmine #73185).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiCollectionWithoutEntityqueueTest extends KernelTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The popin of the widget opens, without the queue fields.
   */
  public function testElementWithoutEntityqueue(): void {
    $element = [
      '#parents' => ['collection'],
      '#default_value' => [
        'resource' => 'node--news',
        'entity_queue' => 'featured',
        'entity_queue_field_id' => 'drupal_internal__nid',
      ],
    ];
    $form = [];
    $element = JsonApiCollectionElement::processElement($element, new FormState(), $form);

    $this->assertFalse($element['entity_queue']['#access']);
    $this->assertSame([], $element['entity_queue']['#options']);
    // The stored values are kept.
    $this->assertSame('featured', $element['entity_queue']['#default_value']);
    $this->assertFalse($element['entity_queue_field_id']['#access']);
    $this->assertSame('drupal_internal__nid', $element['entity_queue_field_id']['#default_value']);
  }

  /**
   * A stored queue is not used: the filters of the widget apply.
   */
  public function testGeneratorIgnoresStoredQueue(): void {
    $result = $this->generator()->fetch([
      // No route: an empty collection, without sub-request.
      'resource' => 'node--news',
      'filters' => ['page[limit]=3'],
      'entity_queue' => 'featured',
      'entity_queue_field_id' => 'drupal_internal__nid',
    ]);

    $this->assertSame(['page' => ['limit' => '3']], $result['filters']);
    $this->assertSame([], $result['data']->data);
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
