<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Settings of a JSON:API collection that a webmaster may not change.
 *
 * The settings that decide the query of a json_api_collection (resource,
 * filters, entity queue, vocabularies, id, cache) were hidden in CSS only
 * from an account without "administer field views dynamic field settings":
 * the value of the dynamic field, JSON sent by the browser, was saved as sent
 * (Redmine #73134). The edit form of the node is submitted with a value of
 * the field that changes them. vactory_decoupled is not installed (its
 * dependencies are heavy): its widget alter runs through the test module.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiCollectionLockedSettingsTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

  /**
   * Template of the test module: a collection in each component, one more.
   */
  const WIDGET = 'vactory_decoupled_json_api_lock_test:collection';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The node, saved by an administrator.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies(['node', 'vactory_dynamic_field', 'vactory_decoupled_json_api_lock_test']);
    // Node and its schema are installed by the module installer.
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'node',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create(['field_name' => 'field_df', 'entity_type' => 'node', 'bundle' => 'page', 'label' => 'DF'])->save();
    EntityFormDisplay::create(['targetEntityType' => 'node', 'bundle' => 'page', 'mode' => 'default', 'status' => TRUE])
      ->setComponent('title', ['type' => 'string_textfield'])
      ->setComponent('field_df', ['type' => 'field_wysiwyg_dynamic_widget'])
      ->save();

    // The first account is the super user: not used.
    $this->createUser();
    // Saved by an administrator: the list of component 0 is set for this page.
    $this->node = Node::create([
      'type' => 'page',
      'title' => 'Page',
      'field_df' => ['widget_id' => self::WIDGET, 'widget_data' => json_encode($this->saved())],
    ]);
    $this->node->save();
  }

  /**
   * The value saved by the administrator.
   */
  protected function saved(): array {
    return [
      0 => [
        'title' => 'First',
        '_weight' => 1,
        'list' => [
          'resource' => 'node--page',
          'filters' => ['fields[node--page]=title', 'page[limit]=6'],
          'id' => 'page_list',
          'cache_tags' => 'node_list:page',
        ],
      ],
    ];
  }

  /**
   * The value sent by a browser that shows the hidden settings.
   */
  protected function sent(): array {
    $tampered = [
      'resource' => 'user--user',
      'filters' => ['fields[user--user]=name,mail'],
      'id' => 'changed',
      'cache_tags' => '',
      'cache_contexts' => 'user',
      'entity_queue' => 'other_queue',
      'entity_queue_field_id' => 'drupal_internal__uid',
      'vocabularies' => ['tags' => 'tags'],
      'optional_filters_data' => ['taxonomy_term' => ['tags' => '3']],
    ];
    return [
      'extra_field' => ['group_more' => ['list' => $tampered]],
      0 => ['title' => 'First, edited', '_weight' => 1, 'list' => $tampered],
      // A component added in the modal.
      1 => ['title' => 'Second', '_weight' => 2, 'list' => $tampered],
      // Not a collection value.
      2 => ['title' => 'Third', '_weight' => 3, 'list' => 'user--user'],
    ];
  }

  /**
   * Without the permission: the settings of the saved value or template.
   */
  public function testWebmasterCannotChangeTheSettings(): void {
    $this->setUpCurrentUser([], ['access content', 'edit any page content']);
    $data = $this->submit();

    // Saved value of this page, completed by the template.
    $this->assertSame([
      'cache_tags' => 'node_list:page',
      'filters' => ['fields[node--page]=title', 'page[limit]=6'],
      'id' => 'page_list',
      'optional_filters_data' => ['taxonomy_term' => ['tags' => '3']],
      'resource' => 'node--page',
    ], $this->sorted($data[0]['list']));
    // New component, and extra field: the template.
    $this->assertSame([
      'filters' => ['fields[node--page]=title', 'page[limit]=3'],
      'id' => 'template_list',
      'optional_filters_data' => ['taxonomy_term' => ['tags' => '3']],
      'resource' => 'node--page',
    ], $this->sorted($data[1]['list']));
    $this->assertSame([
      'filters' => ['fields[node--page]=title', 'page[limit]=3'],
      'id' => 'template_list',
      'resource' => 'node--page',
    ], $this->sorted($data[2]['list']));
    $this->assertSame([
      'filters' => ['fields[node--article]=title'],
      'optional_filters_data' => ['taxonomy_term' => ['tags' => '3']],
      'resource' => 'node--article',
    ], $this->sorted($data['extra_field']['group_more']['list']));
    // The other fields are saved as sent.
    $this->assertSame('First, edited', $data[0]['title']);
    $this->assertSame('Second', $data[1]['title']);
  }

  /**
   * Characterization: with the permissions, saved as sent.
   */
  public function testAdministratorChangesTheSettings(): void {
    // Administrator role: every permission, those of vactory_dynamic_field
    // and entityqueue (not installed here) included.
    $this->setUpCurrentUser([], [], TRUE);
    $this->assertSame($this->sent(), $this->submit());
  }

  /**
   * Submits the edit form of the node, returns the saved value of the field.
   */
  protected function submit(): array {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('node', 'default')->setEntity($this->node);
    $form_state = (new FormState())->setValues([
      'title' => [['value' => 'Page']],
      'field_df' => [['widget_id' => self::WIDGET, 'widget_data' => json_encode($this->sent())]],
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    $this->assertSame([], array_map('strval', $form_state->getErrors()));
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->node->id());
    return json_decode($node->get('field_df')->widget_data, TRUE);
  }

  /**
   * Keys sorted, for the comparison.
   */
  protected function sorted(array $value): array {
    ksort($value);
    return $value;
  }

}
