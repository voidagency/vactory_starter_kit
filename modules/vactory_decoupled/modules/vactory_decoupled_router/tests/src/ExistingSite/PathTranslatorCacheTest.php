<?php

namespace Drupal\Tests\vactory_decoupled_router\ExistingSite;

use Drupal\pathauto\PathautoState;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The /api/router endpoint is cached, and stays right (Redmine #72868).
 *
 * The content of the answers is pinned by PathTranslatorTest and the other
 * tests of the router, unchanged by the cache. Here: the answer is served by
 * the page cache, and a page created, renamed, archived or given an alias is
 * seen at the next request of the same path.
 *
 * @group vactory_decoupled_router
 */
class PathTranslatorCacheTest extends ExistingSiteBase {

  /**
   * Requests the router and returns the decoded JSON.
   */
  protected function translate(string $path, array $query = []): array {
    $this->drupalGet('/api/router', [
      'query' => ['path' => $path] + $query,
      'language' => \Drupal::languageManager()->getLanguage('en'),
    ]);
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertIsArray($data, 'The router answers JSON.');
    return $data;
  }

  /**
   * A path that becomes a page, renamed, archived, then published again.
   */
  public function testPathFollowsTheContent(): void {
    $alias = '/pt-cache-' . strtolower($this->randomMachineName(10));

    $this->assertSame(404, $this->translate($alias)['status']);
    $this->translate($alias);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'Served by the page cache.');

    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Router cache ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'langcode' => 'en',
      'path' => ['alias' => $alias, 'pathauto' => PathautoState::SKIP],
    ]);
    $data = $this->translate($alias);
    $this->assertSame(200, $data['status']);
    $this->assertSame($node->uuid(), $data['entity']['uuid']);

    $node->set('title', 'Renamed ' . $this->randomMachineName(8))->save();
    $this->assertSame($node->label(), $this->translate($alias)['entity']['label']);

    $node->set('moderation_state', 'archived');
    $node->save();
    $this->assertSame(404, $this->translate($alias)['status']);

    // Published again, with a second alias (the first one is kept).
    $this->assertSame(404, $this->translate($alias . '-second')['status']);
    $node->set('moderation_state', 'published');
    $node->set('path', ['alias' => $alias . '-second', 'pathauto' => PathautoState::SKIP]);
    $node->save();
    $this->assertSame($node->uuid(), $this->translate($alias)['entity']['uuid'] ?? NULL);
    $this->assertSame($node->uuid(), $this->translate($alias . '-second')['entity']['uuid'] ?? NULL);
  }

  /**
   * The preview of a draft is never cached.
   */
  public function testPreviewIsNotCached(): void {
    $this->translate('/node', ['preview' => 1]);
    $this->translate('/node', ['preview' => 1]);
    $this->assertNotSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'));
  }

}
