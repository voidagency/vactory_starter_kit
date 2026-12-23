<?php

namespace Drupal\Tests\vactory_dynamic_field_last_nodes\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The "last nodes" widget works on a site without entityqueue.
 *
 * Entityqueue is not a dependency of the module. The render of a widget that
 * uses a queue and the validation of the popin used the queues without
 * checking the module: on a site without it, they failed (Redmine #73185).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class LastNodesWithoutEntityqueueTest extends KernelTestBase {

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
    'vactory_dynamic_field_last_nodes',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
    NodeType::create(['type' => 'news', 'name' => 'News'])->save();
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * A widget that uses a queue lists the last nodes of its content type.
   */
  public function testRenderWithStoredQueue(): void {
    $news = Node::create(['type' => 'news', 'title' => 'News']);
    $news->save();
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

    $this->assertSame([$news->id()], array_values($content['components'][0]['node_ids']));
  }

  /**
   * The popin rejects a queue: none exists on the site.
   */
  public function testValidationWithQueue(): void {
    $form = [
      'components' => [
        [
          'group_content_type' => [],
          'group_taxonomy' => [],
          'group_entity_queue' => [],
          'group_display_mode' => [],
        ],
      ],
    ];
    $form_state = new FormState();
    $form_id = 'dynamic_field_modal_form';
    // As the form builder does.
    $this->container->get('module_handler')->alter(['form', 'form_' . $form_id], $form, $form_state, $form_id);
    $form_state->setValues([
      'components' => [
        [
          'group_taxonomy' => ['taxonomy_field_name' => ''],
          'group_content_type' => ['content_type' => 'news'],
          'group_entity_queue' => ['entity_queue' => 'featured'],
        ],
      ],
    ]);
    foreach ($form['#validate'] as $validate) {
      $validate($form, $form_state);
    }

    $this->assertSame(["Entity queue doesn't exist."], array_map('strval', array_values($form_state->getErrors())));
  }

}
