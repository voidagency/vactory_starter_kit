<?php

namespace Drupal\Tests\vactory_decoupled\Traits;

use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Traits\OneTimeLoginTrait;

/**
 * Pages, login and requests for the tests of the /_menus endpoint.
 *
 * Used by ExistingSite tests: requests go over HTTP to the site under test,
 * as the decoupled frontend sends them.
 */
trait MenusEndpointTrait {

  use OneTimeLoginTrait;

  /**
   * Creates a published or unpublished page.
   *
   * @param bool $published
   *   Whether the page is published.
   * @param array $values
   *   Other field values of the page.
   */
  protected function createPage(bool $published, array $values = []): NodeInterface {
    $node = $this->createNode($values + [
      'type' => 'vactory_page',
      'title' => ($published ? 'Published' : 'Unpublished') . ' page ' . $this->randomMachineName(8),
      'status' => (int) $published,
    ]);
    // With content moderation the state decides, not "status".
    if ($node->hasField('moderation_state')) {
      $node->set('moderation_state', $published ? 'published' : 'draft');
      $node->save();
    }
    $this->assertSame($published, $node->isPublished());
    return $node;
  }

  /**
   * Requests the endpoint for a menu and returns the decoded answer.
   *
   * @param string $menu_name
   *   Machine name of the menu.
   * @param array $query
   *   Query parameters added to the menu name.
   *
   * @return array
   *   The decoded JSON answer.
   */
  protected function requestMenu(string $menu_name, array $query = []): array {
    $this->drupalGet('/_menus', [
      'query' => ['menu_name' => $menu_name] + $query,
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($data);
    $this->assertSame(['items', 'json'], array_keys($data));
    $this->assertSame($data['items'], json_decode($data['json'], TRUE));
    return $data;
  }

}
