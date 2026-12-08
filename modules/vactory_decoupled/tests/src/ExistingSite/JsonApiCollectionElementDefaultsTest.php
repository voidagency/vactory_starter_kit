<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\vactory_decoupled\Element\JsonApiCollectionElement;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The JSON:API collection element builds without its optional values.
 *
 * A new collection widget has no filters, cache_tags nor cache_contexts yet:
 * processElement() read them without guard and logged "Undefined array key"
 * warnings in the template modal (Redmine #72285).
 *
 * @group vactory_decoupled
 */
class JsonApiCollectionElementDefaultsTest extends ExistingSiteBase {

  /**
   * Builds the element and returns the PHP warnings raised meanwhile.
   */
  protected function processWarnings(array $default_value): array {
    $element = [
      '#default_value' => $default_value,
      '#parents' => ['collection'],
    ];
    $complete_form = [];
    $warnings = [];
    set_error_handler(function (int $errno, string $message) use (&$warnings) {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE);
    try {
      JsonApiCollectionElement::processElement($element, new FormState(), $complete_form);
    }
    finally {
      restore_error_handler();
    }
    $this->assertArrayHasKey('cache_contexts', $element);
    return $warnings;
  }

  /**
   * A new widget: only the resource is set.
   */
  public function testNewWidgetWithoutOptionalValues(): void {
    $this->assertSame([], $this->processWarnings(['resource' => 'node--vactory_news']));
    $this->assertSame([], $this->processWarnings([]));
  }

  /**
   * Stored values, as arrays or as strings, are shown one per line.
   */
  public function testStoredValues(): void {
    $element = [
      '#default_value' => [
        'resource' => 'node--vactory_news',
        'filters' => ['page[limit]=3', 'sort=-created'],
        'cache_tags' => 'node_list',
        'cache_contexts' => ['url.query_args', 'languages'],
      ],
      '#parents' => ['collection'],
    ];
    $complete_form = [];
    JsonApiCollectionElement::processElement($element, new FormState(), $complete_form);
    $this->assertSame("page[limit]=3\nsort=-created", $element['filters']['#default_value']);
    $this->assertSame('node_list', $element['cache_tags']['#default_value']);
    $this->assertSame("url.query_args\nlanguages", $element['cache_contexts']['#default_value']);
  }

}
