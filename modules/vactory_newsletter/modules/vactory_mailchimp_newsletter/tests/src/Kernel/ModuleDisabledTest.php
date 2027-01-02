<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * With the module disabled, the newsletter test fields are not defined.
 *
 * @group vactory_mailchimp_newsletter
 */
#[RunTestsInSeparateProcesses]
class ModuleDisabledTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'options',
    'datetime',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'newsletter', 'name' => 'Newsletter'])->save();
  }

  /**
   * The three fields are absent and the status report is clean.
   */
  public function testFieldsAreNotDefined(): void {
    $definitions = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('node');
    foreach (['tester_email', 'test_audience', 'send_test'] as $name) {
      $this->assertArrayNotHasKey($name, $definitions, $name . ' is not defined.');
    }
    $summary = \Drupal::service('entity.definition_update_manager')->getChangeSummary();
    $this->assertSame([], $summary['node'] ?? [], 'The status report reports no node change.');
  }

}
