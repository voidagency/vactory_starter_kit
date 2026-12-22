<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled\Element\JsonApiCollectionElement;

/**
 * Settings of a JSON:API collection that a webmaster may not change.
 *
 * The settings that decide the query (resource, filters, entity queue,
 * vocabularies, id, cache) were hidden in CSS only from an account without
 * "administer field views dynamic field settings": a value sent for them was
 * saved (Redmine #73134). The form is submitted with the element as the
 * modal of the dynamic field builds it (process and value callbacks of the
 * element).
 *
 * @group vactory_decoupled
 */
class JsonApiCollectionLockedSettingsTest extends KernelTestBase {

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
  ];

  /**
   * Value of the field: settings of the template.
   */
  const STORED = [
    'resource' => 'node--vactory_news',
    // A list, as in the settings.yml of the templates.
    'filters' => ['fields[node--vactory_news]=title', 'page[limit]=3'],
    'entity_queue' => '',
    'entity_queue_field_id' => '',
    'vocabularies' => [],
    'id' => 'news_latest',
    'cache_tags' => 'node_list:vactory_news',
    'cache_contexts' => '',
  ];

  /**
   * Values sent by a browser that shows the hidden settings.
   */
  const SENT = [
    'resource' => 'user--user',
    'filters' => 'fields[user--user]=name,mail',
    'entity_queue' => 'other_queue',
    'entity_queue_field_id' => 'drupal_internal__uid',
    'id' => 'changed',
    'cache_tags' => '',
    'cache_contexts' => 'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    // User 1 is not the account of the tests.
    $this->createUser();
  }

  /**
   * Without the permission, the settings sent are ignored.
   */
  public function testWebmasterCannotChangeTheSettings(): void {
    $this->setUpCurrentUser([], ['access content']);
    $value = $this->submit();
    foreach (array_keys(self::SENT) as $key) {
      $this->assertSame(self::STORED[$key], $value[$key], $key);
    }
  }

  /**
   * With the permissions, the settings sent are saved (unchanged).
   */
  public function testAdministratorChangesTheSettings(): void {
    // Administrator role: every permission, those of vactory_dynamic_field
    // (not installed here) included.
    $this->setUpCurrentUser([], [], TRUE);
    $value = $this->submit();
    foreach (['entity_queue', 'entity_queue_field_id', 'id', 'cache_tags', 'cache_contexts'] as $key) {
      $this->assertSame(self::SENT[$key], $value[$key], $key);
    }
    // Filters sent are saved one per line, as before.
    $this->assertSame(['fields[user--user]=name,mail'], (array) $value['filters']);
    // No such resource on this site: the choice is refused by the select,
    // the value sent is the one the form holds.
    $this->assertSame('user--user', $value['resource']);
  }

  /**
   * Submits the form with the values sent, returns the value of the element.
   */
  private function submit(): array {
    $form_object = new class() implements FormInterface {

      /**
       * {@inheritdoc}
       */
      public function getFormId() {
        return 'vactory_decoupled_json_api_collection_test';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state) {
        $info = (new JsonApiCollectionElement([], 'json_api_collection', []))->getInfo();
        $form['collection'] = [
          '#type' => 'json_api_collection',
          '#value_callback' => [JsonApiCollectionElement::class, 'valueCallback'],
          '#default_value' => JsonApiCollectionLockedSettingsTest::STORED,
        ] + $info;
        return $form;
      }

      /**
       * {@inheritdoc}
       */
      public function validateForm(array &$form, FormStateInterface $form_state) {
      }

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state) {
      }

    };
    $form_state = (new FormState())->setValues(['collection' => self::SENT]);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return $form_state->getValue('collection');
  }

}
