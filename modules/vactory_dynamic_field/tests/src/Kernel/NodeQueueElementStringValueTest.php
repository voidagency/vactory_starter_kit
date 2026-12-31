<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_dynamic_field_decoupled\Element\NodeQueueElement;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * NodeQueueElement::processElement() accepts a string of nodes.
 *
 * After an AJAX rebuild of the popin, #default_value['nodes'] is the raw
 * autocomplete string (« Titre (12), Titre (13) »), not a list of target_id.
 * It used to be traversed as an array: « foreach() argument must be of type
 * array|object, string given » on every rebuild (Redmine #73229).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class NodeQueueElementStringValueTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'dblog',
    'file',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'vactory_dynamic_field_decoupled',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system']);
    $this->setUpCurrentUser(['uid' => 1]);
  }

  /**
   * A string of nodes does not raise a warning and yields no default node.
   */
  public function testStringValueDoesNotWarn(): void {
    $element = [
      '#attributes' => ['data-drupal-selector' => 'edit-df-0'],
      '#parents' => ['df', 0],
      '#default_value' => [
        'resource' => 'node--vactory_page',
        'nodes' => 'Page (1), Other (2)',
      ],
    ];
    $form_state = new FormState();
    $complete_form = [];
    $warnings = [];
    set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
      if ($severity === E_WARNING) {
        $warnings[] = $message;
        return TRUE;
      }
      return FALSE;
    });
    try {
      NodeQueueElement::processElement($element, $form_state, $complete_form);
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $warnings);
    $this->assertSame([], $element['nodes']['#default_value']);
  }

  /**
   * A list of target_id still loads the nodes as default value.
   */
  public function testArrayValueStillLoadsNodes(): void {
    $node = Node::create([
      'type' => 'vactory_page',
      'title' => 'Page',
    ]);
    $node->save();
    $element = [
      '#attributes' => ['data-drupal-selector' => 'edit-df-0'],
      '#parents' => ['df', 0],
      '#default_value' => [
        'resource' => 'node--vactory_page',
        'nodes' => [['target_id' => $node->id()]],
      ],
    ];
    $form_state = new FormState();
    $complete_form = [];
    NodeQueueElement::processElement($element, $form_state, $complete_form);
    $this->assertCount(1, $element['nodes']['#default_value']);
    $this->assertSame($node->id(), $element['nodes']['#default_value'][0]->id());
  }

}
