<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Cross content widget of a decoupled dynamic field and q[entity_id].
 *
 * The widget reads the current node from q[entity_id]. Without a usable
 * value (missing, not a number, unknown node) the formatter loaded a NULL
 * node and the response was a 500. It now renders an empty value, like a
 * content type without cross content. A valid value keeps the related
 * contents of the node.
 *
 * Redmine #72114.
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
   * Without a usable q[entity_id], the widget is empty and nothing fails.
   *
   * @dataProvider unusableEntityIdProvider
   */
  public function testUnusableEntityIdRendersEmpty(?string $entity_id): void {
    $query = $entity_id === NULL ? ['q' => ['other' => '1']] : ['q' => ['entity_id' => $entity_id]];
    $this->assertSame([], $this->format($query));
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

    $value = $this->format(['q' => ['entity_id' => (string) $page->id()]]);
    $this->assertArrayHasKey('data', $value);
  }

  /**
   * A valid q[entity_id] keeps the related contents, without the node itself.
   */
  public function testValidEntityIdListsOtherNodes(): void {
    $value = $this->format(['q' => ['entity_id' => (string) $this->current]]);

    $this->assertArrayHasKey('data', $value);
    $nids = array_map(
      static fn($item) => (int) $item->attributes->drupal_internal__nid,
      $value['data']->data ?? []
    );
    sort($nids);
    $this->assertSame($this->others, $nids);
  }

  /**
   * Formats a cross content component as DynamicFieldManager does.
   *
   * @param array $query
   *   The query string of the decoupled request.
   *
   * @return mixed
   *   The formatted value.
   */
  private function format(array $query): mixed {
    $default = [
      'resource' => 'node--' . $this->bundle,
      'filters' => ['fields[node--' . $this->bundle . ']=drupal_internal__nid,title'],
    ];
    $value = $default;
    // DynamicFieldManager::applyFormatters() adds the widget uuid.
    $info = [
      'type' => 'json_api_cross_content',
      'options' => ['#default_value' => $default],
      'uuid' => 'vdcc_test:cross_content',
    ];
    $cacheability = new CacheableMetadata();

    $request_stack = \Drupal::requestStack();
    $request_stack->push(Request::create('/', 'GET', $query));
    try {
      \Drupal::moduleHandler()->alter('decoupled_df_format', $value, $info, $cacheability);
    }
    finally {
      $request_stack->pop();
    }
    return $value;
  }

}
