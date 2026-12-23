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
 * Settings of cross bundles and of a view that a webmaster may not change.
 *
 * The json_api_cross_bundles element (entity type, filters, entity queue,
 * vocabularies, id, cache) and the dynamic_views element (view, display,
 * limit, arguments, fields, vocabularies, entity queue) hide their settings
 * in CSS only from an account without "administer field views dynamic field
 * settings", as json_api_collection did (Redmine #73134): the value of the
 * dynamic field, JSON sent by the browser, was saved as sent (Redmine
 * #73144). The edit form of the node is submitted with a value of the field
 * that changes them. vactory_decoupled is not installed (its dependencies are
 * heavy): its widget alter runs through the test module.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class CrossBundlesAndViewsLockedSettingsTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

  /**
   * Template: cross bundles in each component, a view in the common fields.
   */
  const WIDGET = 'vactory_decoupled_json_api_lock_test:cross-views';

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
    // Saved by an administrator: the settings of component 0 and of the view.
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
      'extra_field' => [
        'group_more' => [
          'views' => [
            'views_id' => 'content',
            'views_display_id' => 'page_1',
            'limit' => '4',
            'fields' => ['nid' => 'id', 'title' => 'title'],
          ],
        ],
      ],
      0 => [
        'title' => 'First',
        '_weight' => 1,
        'cross' => [
          'resource' => ['entity_type' => 'node', 'bundle' => ['page' => 'page']],
          'filters' => ['fields[node--page]=title', 'page[limit]=6'],
          'id' => 'page_cross',
        ],
      ],
    ];
  }

  /**
   * The value sent by a browser that shows the hidden settings.
   */
  protected function sent(): array {
    $cross = [
      'resource' => ['entity_type' => 'user', 'bundle' => ['article' => 'article']],
      'filters' => ['fields[user--user]=name,mail'],
      'id' => 'changed',
      'cache_tags' => '',
      'cache_contexts' => 'user',
      'entity_queue' => 'other_queue',
      'entity_queue_field_id' => 'drupal_internal__uid',
      'vocabularies' => ['tags' => 'tags'],
    ];
    return [
      'extra_field' => [
        'group_more' => [
          'views' => [
            'views_id' => 'user_admin_people',
            'views_display_id' => 'page_1',
            'limit' => '500',
            'args' => ['1'],
            'entity_queue' => 'other_queue',
            'fields' => ['mail' => 'mail'],
            'vocabularies' => ['tags' => 'tags'],
            // Filters of the view, shown to the contributors.
            'filters' => ['theme' => [['target_id' => '3']]],
          ],
        ],
      ],
      0 => ['title' => 'First, edited', '_weight' => 1, 'cross' => $cross],
      // A component added in the modal.
      1 => ['title' => 'Second', '_weight' => 2, 'cross' => $cross],
      // Not an element value.
      2 => ['title' => 'Third', '_weight' => 3, 'cross' => ['resource' => 'user--user']],
    ];
  }

  /**
   * Without the permission: the settings of the saved value or template.
   */
  public function testWebmasterCannotChangeTheSettings(): void {
    $this->setUpCurrentUser([], ['access content', 'edit any page content']);
    $data = $this->submit();

    // Saved value of this page, completed by the template; the bundles,
    // shown in the form, as sent.
    $this->assertSame([
      'filters' => ['fields[node--page]=title', 'page[limit]=6'],
      'id' => 'page_cross',
      'resource' => ['bundle' => ['article' => 'article'], 'entity_type' => 'node'],
    ], $this->sorted($data[0]['cross']));
    // New component: the template.
    $this->assertSame([
      'filters' => ['fields[node--page]=title'],
      'id' => 'template_cross',
      'resource' => ['bundle' => ['article' => 'article'], 'entity_type' => 'node'],
    ], $this->sorted($data[1]['cross']));
    $this->assertSame([
      'filters' => ['fields[node--page]=title'],
      'id' => 'template_cross',
      'resource' => ['entity_type' => 'node'],
    ], $this->sorted($data[2]['cross']));
    // The view: saved value; its filters as sent.
    $this->assertSame([
      'fields' => ['nid' => 'id', 'title' => 'title'],
      'filters' => ['theme' => [['target_id' => '3']]],
      'limit' => '4',
      'views_display_id' => 'page_1',
      'views_id' => 'content',
    ], $this->sorted($data['extra_field']['group_more']['views']));
    // The other fields are saved as sent.
    $this->assertSame('First, edited', $data[0]['title']);
    $this->assertSame('Second', $data[1]['title']);
  }

  /**
   * A new page: the settings of the template.
   */
  public function testWebmasterNewPage(): void {
    $this->setUpCurrentUser([], ['access content', 'create page content']);
    $node = Node::create(['type' => 'page']);
    $data = $this->submit($node);
    $this->assertSame([
      'fields' => ['nid' => 'id'],
      'filters' => ['theme' => [['target_id' => '3']]],
      'views_display_id' => 'page_1',
      'views_id' => 'content',
    ], $this->sorted($data['extra_field']['group_more']['views']));
    $this->assertSame('template_cross', $data[0]['cross']['id']);
    $this->assertSame('node', $data[0]['cross']['resource']['entity_type']);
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
   * Submits the form of the node, returns the saved value of the field.
   */
  protected function submit(?NodeInterface $node = NULL): array {
    $node ??= $this->node;
    $form_object = $this->container->get('entity_type.manager')->getFormObject('node', 'default')->setEntity($node);
    $form_state = (new FormState())->setValues([
      'title' => [['value' => 'Page']],
      'field_df' => [['widget_id' => self::WIDGET, 'widget_data' => json_encode($this->sent())]],
      'op' => 'Save',
    ]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    $this->assertSame([], array_map('strval', $form_state->getErrors()));
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($form_object->getEntity()->id());
    return json_decode($node->get('field_df')->widget_data, TRUE);
  }

  /**
   * Keys sorted, for the comparison.
   */
  protected function sorted(array $value): array {
    ksort($value);
    if (isset($value['resource']) && is_array($value['resource'])) {
      ksort($value['resource']);
    }
    return $value;
  }

}
