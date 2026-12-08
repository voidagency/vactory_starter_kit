<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cross content widget of a decoupled dynamic field and its current node.
 *
 * The widget reads the current node from q[entity_id]. Without a usable
 * value (missing, not a number, unknown node) the formatter loaded a NULL
 * node and the response was a 500 (Redmine #72114).
 *
 * The front never sends q[entity_id]: it reads the collection computed in
 * the JSON:API resource of the node. Without a usable q[entity_id], the node
 * of the route (JSON:API resource, canonical page) is used, then the one of
 * the main request (Redmine #72271). Without any node, the widget renders an
 * empty value, like a content type without cross content.
 *
 * @group vactory_decoupled
 */
class CrossContentEntityIdTest extends VactoryExistingSiteBase {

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
  private string $bundle;

  /**
   * The node read from q[entity_id] in the valid case.
   *
   * @var int
   */
  private int $current;

  /**
   * The other nodes of the type.
   *
   * @var int[]
   */
  private array $others = [];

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
    // Created by the node type form when cross content is enabled. It needs
    // the default displays of the type, which the node type form creates.
    foreach (['entity_form_display', 'entity_view_display'] as $display) {
      \Drupal::entityTypeManager()->getStorage($display)->create([
        'targetEntityType' => 'node',
        'bundle' => $this->bundle,
        'mode' => 'default',
        'status' => TRUE,
      ])->save();
    }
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
    $term = $this->createTerm($vocabulary);
    $node = [
      'type' => $this->bundle,
      'status' => 1,
      'langcode' => \Drupal::languageManager()->getCurrentLanguage()->getId(),
      'field_' . $this->bundle => $term->id(),
    ];
    $this->current = (int) $this->createNode(['title' => 'VDCC current'] + $node)->id();
    foreach (['VDCC other 1', 'VDCC other 2'] as $title) {
      $this->others[] = (int) $this->createNode(['title' => $title] + $node)->id();
    }
    sort($this->others);
  }

  /**
   * Without a usable q[entity_id] nor a node, the widget is empty.
   *
   * @dataProvider unusableEntityIdProvider
   */
  public function testUnusableEntityIdRendersEmpty(?string $entity_id): void {
    $this->assertSame([], $this->format($this->request($entity_id)));
  }

  /**
   * Without a usable q[entity_id], the node of the request is used.
   *
   * @dataProvider unusableEntityIdProvider
   */
  public function testRouteNodeWithoutEntityId(?string $entity_id): void {
    $current = Node::load($this->current);
    // JSON:API resource of the node, then canonical page of the node.
    foreach (['entity', 'node'] as $parameter) {
      $value = $this->format($this->request($entity_id, [$parameter => $current]));
      $this->assertSame($this->others, $this->nids($value), $parameter);
    }
    // Sub-request without node: the node of the main request, the one of
    // the test run.
    $main = \Drupal::requestStack()->getMainRequest();
    $main->attributes->set('entity', $current);
    try {
      $value = $this->format($this->request($entity_id));
    }
    finally {
      $main->attributes->remove('entity');
    }
    $this->assertSame($this->others, $this->nids($value), 'main request');
  }

  /**
   * The front path: the JSON:API resource of the node, without q[entity_id].
   *
   * The collection of the cross content paragraph lists the other nodes; a
   * q[entity_id] still takes precedence over the node of the route.
   */
  public function testNodeResourceListsRelatedContents(): void {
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
    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $this->createVolatileDf($widget, $this->bundle),
        'widget_data' => json_encode([['collection' => $this->defaultValue()]]),
      ],
    ]);
    $current = Node::load($this->current);
    $current->set('field_vactory_paragraphs', $paragraph)->save();
    $langcode = $current->language()->getId();

    $query = ['include' => 'field_vactory_paragraphs'];
    $this->assertSame($this->others, $this->resourceNids($current, $langcode, $query));

    $query['q'] = ['entity_id' => (string) $this->others[0]];
    $expected = [$this->current, $this->others[1]];
    sort($expected);
    $this->assertSame($expected, $this->resourceNids($current, $langcode, $query));
  }

  /**
   * Values of q[entity_id] that do not designate a node.
   */
  public static function unusableEntityIdProvider(): array {
    return [
      'missing' => [NULL],
      'not a number' => ['abc'],
      'unknown node' => ['999999999'],
    ];
  }

  /**
   * A node of a type without the related contents field does not fail.
   *
   * The widget is shown on a page whose node type has no field_contenu_lie:
   * there are no chosen related contents, the other rules apply.
   */
  public function testNodeWithoutRelatedContentsField(): void {
    $plain = NodeType::create([
      'type' => $this->bundle . '_p',
      'name' => 'VDCC plain',
    ]);
    $plain->save();
    $this->markEntityForCleanup($plain);
    $page = $this->createNode([
      'type' => $plain->id(),
      'title' => 'VDCC page without field',
      'status' => 1,
    ]);

    $value = $this->format($this->request((string) $page->id()));
    $this->assertArrayHasKey('data', $value);
  }

  /**
   * A valid q[entity_id] keeps the related contents, without the node itself.
   */
  public function testValidEntityIdListsOtherNodes(): void {
    $value = $this->format($this->request((string) $this->current));

    $this->assertArrayHasKey('data', $value);
    $this->assertSame($this->others, $this->nids($value));
  }

  /**
   * The sorted node ids of a formatted cross content collection.
   */
  private function nids(mixed $value): array {
    $nids = array_map(
      static fn($item) => (int) $item->attributes->drupal_internal__nid,
      $value['data']->data ?? []
    );
    sort($nids);
    return $nids;
  }

  /**
   * The sorted node ids of the paragraph collection in a node resource.
   */
  private function resourceNids(Node $node, string $langcode, array $query): array {
    $json = $this->fetchNodeJsonApi($node, $langcode, 200, $query);
    $widget_data = json_decode($json['included'][0]['attributes']['field_vactory_component']['widget_data'] ?? '', TRUE);
    $nids = array_map(
      static fn($item) => (int) $item['attributes']['drupal_internal__nid'],
      $widget_data['components'][0]['collection']['data']['data'] ?? []
    );
    sort($nids);
    return $nids;
  }

  /**
   * The default value of the cross content field.
   */
  private function defaultValue(): array {
    return [
      'resource' => 'node--' . $this->bundle,
      'filters' => ['fields[node--' . $this->bundle . ']=drupal_internal__nid,title'],
    ];
  }

  /**
   * A decoupled request, with q[entity_id] and route parameters.
   *
   * @param string|null $entity_id
   *   The q[entity_id] value, or NULL for none.
   * @param array $attributes
   *   The route parameters of the request.
   */
  private function request(?string $entity_id, array $attributes = []): Request {
    $query = $entity_id === NULL ? ['q' => ['other' => '1']] : ['q' => ['entity_id' => $entity_id]];
    $request = Request::create('/', 'GET', $query);
    $request->attributes->add($attributes);
    return $request;
  }

  /**
   * Formats a cross content component as DynamicFieldManager does.
   *
   * @param \Symfony\Component\HttpFoundation\Request ...$requests
   *   The requests pushed on the stack, the last one is the current one.
   *
   * @return mixed
   *   The formatted value.
   */
  private function format(Request ...$requests): mixed {
    $default = $this->defaultValue();
    $value = $default;
    // DynamicFieldManager::applyFormatters() adds the widget uuid.
    $info = [
      'type' => 'json_api_cross_content',
      'options' => ['#default_value' => $default],
      'uuid' => 'vdcc_test:cross_content',
    ];
    $cacheability = new CacheableMetadata();

    $request_stack = \Drupal::requestStack();
    foreach ($requests as $request) {
      $request_stack->push($request);
    }
    try {
      \Drupal::moduleHandler()->alter('decoupled_df_format', $value, $info, $cacheability);
    }
    finally {
      foreach ($requests as $request) {
        $request_stack->pop();
      }
    }
    return $value;
  }

}
