<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../../../../vactory_dynamic_field/tests/src/Traits/MissingWidgetFixtureTrait.php';

/**
 * JSON:API (Next front) of a widget whose module is not enabled.
 *
 * Fetched over HTTP, as the front does (Redmine #72244). The resource answers
 * 200; the field of a missing widget is an empty value (no widget id, no
 * data), a valid widget keeps its content.
 *
 * @group vactory_decoupled
 */
class MissingWidgetJsonApiTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * Value of a Dynamic Field whose widget is not found.
   */
  const EMPTY_VALUE = ['widget_id' => '', 'widget_data' => '{}'];

  /**
   * Paragraphs of a page: missing widgets empty, the valid one formatted.
   */
  public function testPageParagraphs(): void {
    $this->requireMissingWidgetModule();
    $valid = $this->createComponentParagraph(static::$validWidget, 'Valid paragraph');
    $missing = $this->createComponentParagraph(static::$missingWidget, 'Missing paragraph');
    // A widget folder absent from an enabled platform.
    $no_folder = $this->createComponentParagraph('vactory_banner:no-such-widget', 'No folder paragraph');
    $page = $this->createPageWithParagraphs([$valid, $missing, $no_folder]);

    $document = $this->getJsonApi('jsonapi.node--vactory_page.individual', $page->uuid(), ['include' => 'field_vactory_paragraphs']);

    $included = array_column($document['included'] ?? [], 'attributes', 'id');
    // A missing widget gives an empty value, without the stored data.
    $this->assertSame(static::EMPTY_VALUE, $included[$missing->uuid()]['field_vactory_component']);
    $this->assertSame(static::EMPTY_VALUE, $included[$no_folder->uuid()]['field_vactory_component']);
    $valid_data = $this->widgetData($included[$valid->uuid()]['field_vactory_component']);
    $this->assertSame(static::$validWidget, $valid_data['template']);
    $this->assertSame('Widget Valid paragraph', $valid_data['components'][0]['group_banner_title']['custom_title']);
  }

  /**
   * A content block using a missing widget.
   */
  public function testContentBlock(): void {
    $this->requireMissingWidgetModule();
    $block_content = $this->createComponentBlock(static::$missingWidget, 'Missing block');

    $document = $this->getJsonApi('jsonapi.block_content--vactory_block_component.individual', $block_content->uuid());

    $this->assertSame(static::EMPTY_VALUE, $document['data']['attributes']['field_dynamic_block_components']);
  }

  /**
   * A placed content block using a missing widget, in internal_blocks.
   */
  public function testInternalBlocks(): void {
    $this->requireMissingWidgetModule();
    $page = $this->createPageWithParagraphs([
      $this->createComponentParagraph(static::$validWidget, 'Valid paragraph'),
    ]);
    $alias = '/df-missing-' . strtolower($this->randomMachineName(8));
    $page->set('path', ['alias' => $alias, 'pathauto' => 0])->save();
    $block_id = $this->placeBlock($this->createComponentBlock(static::$missingWidget, 'Missing block'), $alias);

    $document = $this->getJsonApi('jsonapi.node--vactory_page.individual', $page->uuid());

    $blocks = array_column($document['data']['attributes']['internal_blocks'] ?? [], NULL, 'id');
    $this->assertArrayHasKey($block_id, $blocks);
    $this->assertSame(static::EMPTY_VALUE, $blocks[$block_id]['content']);
  }

  /**
   * Fetches a JSON:API resource anonymously, asserts 200, decodes it.
   */
  protected function getJsonApi(string $route, string $uuid, array $query = []): array {
    $options = ['absolute' => TRUE, 'query' => $query];
    $url = Url::fromRoute($route, ['entity' => $uuid], $options)->toString();
    $response = \Drupal::httpClient()->get($url, [
      'headers' => ['Accept' => 'application/vnd.api+json'],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), $url . "\n" . substr((string) $response->getBody(), 0, 500));
    return json_decode((string) $response->getBody(), TRUE);
  }

  /**
   * Decoded widget_data of a Dynamic Field attribute.
   */
  protected function widgetData(array $field): array {
    $widget_data = $field['widget_data'] ?? $field[0]['widget_data'];
    return is_string($widget_data) ? json_decode($widget_data, TRUE) : $widget_data;
  }

}
