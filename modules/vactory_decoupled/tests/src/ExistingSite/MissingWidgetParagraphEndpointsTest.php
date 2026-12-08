<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../../../../vactory_dynamic_field/tests/src/Traits/MissingWidgetFixtureTrait.php';

/**
 * Live mode paragraph endpoints and a widget whose module is not enabled.
 *
 * Over HTTP, with the "edit content live mode" permission (Redmine #72244):
 * a paragraph of a missing widget is duplicated as is; a new paragraph is
 * not created from a missing widget (400), but still from a valid one.
 *
 * @group vactory_decoupled
 */
class MissingWidgetParagraphEndpointsTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requireMissingWidgetModule();
    $this->logInByOneTimeLink($this->createUser([
      'access content',
      'edit content live mode',
    ]));
  }

  /**
   * Duplicating a paragraph of a missing widget copies its value as is.
   */
  public function testDuplicateMissingWidgetParagraph(): void {
    $missing = $this->createComponentParagraph(static::$missingWidget, 'Missing paragraph');
    $page = $this->createPageWithParagraphs([
      $this->createComponentParagraph(static::$validWidget, 'Valid paragraph'),
      $missing,
    ]);

    $status = $this->postJson('vactory_decoupled.duplicate_paragraph', [
      'paragraph_id' => $missing->id(),
      'nid' => $page->id(),
      'parent_id' => $page->id(),
      'weight' => 2,
    ]);

    $this->assertSame(200, $status);
    $paragraphs = $this->paragraphsOf($page);
    $this->assertCount(3, $paragraphs);
    $copy = end($paragraphs);
    $this->assertNotEquals($missing->id(), $copy->id());
    $this->assertSame($missing->get('field_vactory_component')->getValue(), $copy->get('field_vactory_component')->getValue());
  }

  /**
   * No new paragraph from a missing widget; a valid widget still works.
   */
  public function testNewParagraph(): void {
    $page = $this->createPageWithParagraphs([
      $this->createComponentParagraph(static::$validWidget, 'Valid paragraph'),
    ]);

    $missing_paragraphs = \Drupal::entityQuery('paragraph')
      ->accessCheck(FALSE)
      ->condition('field_vactory_component.widget_id', static::$missingWidget);
    $before = (clone $missing_paragraphs)->execute();

    $status = $this->postJson('vactory_decoupled.insert_widget', [
      'nid' => $page->id(),
      'widget_id' => static::$missingWidget,
      'weight' => 1,
    ]);
    $created = array_diff($missing_paragraphs->execute(), $before);
    // Clean up what a regression would create, before asserting.
    $storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $storage->delete($storage->loadMultiple($created));
    $this->assertSame(400, $status);
    $this->assertSame([], $created);
    $this->assertCount(1, $this->paragraphsOf($page));

    $status = $this->postJson('vactory_decoupled.insert_widget', [
      'nid' => $page->id(),
      'widget_id' => static::$validWidget,
      'weight' => 1,
    ]);
    $this->assertSame(200, $status);
    $paragraphs = $this->paragraphsOf($page);
    $this->assertCount(2, $paragraphs);
    $this->assertSame(static::$validWidget, end($paragraphs)->get('field_vactory_component')->widget_id);
  }

  /**
   * Posts a JSON body to a route; returns the status code.
   */
  protected function postJson(string $route, array $body): int {
    $client = $this->getSession()->getDriver()->getClient();
    $client->request('POST', Url::fromRoute($route)->setAbsolute()->toString(), [], [], [
      'CONTENT_TYPE' => 'application/json',
    ], Json::encode($body));
    return $client->getInternalResponse()->getStatusCode();
  }

  /**
   * Paragraphs of a page, reloaded; each one is cleaned up after the test.
   *
   * @return \Drupal\paragraphs\Entity\Paragraph[]
   *   The paragraphs, in order.
   */
  protected function paragraphsOf(NodeInterface $page): array {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$page->id()]);
    $paragraphs = [];
    foreach ($storage->load($page->id())->get('field_vactory_paragraphs') as $item) {
      $this->markEntityForCleanup($item->entity);
      $paragraphs[] = $item->entity;
    }
    return $paragraphs;
  }

}
