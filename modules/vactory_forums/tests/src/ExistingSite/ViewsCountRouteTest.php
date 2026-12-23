<?php

namespace Drupal\Tests\vactory_forums\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\node\NodeInterface;

/**
 * The forum views counter route, called over HTTP like the front does.
 *
 * @group vactory_forums
 */
class ViewsCountRouteTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_forums'];

  /**
   * A forum topic: its counter goes up by one.
   */
  public function testForumCounterIncremented(): void {
    $forum = $this->createNode([
      'type' => 'vactory_forum',
      'title' => 'Forum views count test',
      'status' => NodeInterface::PUBLISHED,
      'field_forum_views_count' => 4,
    ]);

    $this->assertSame(200, $this->patch((int) $forum->id()));
    $this->assertSame(5, (int) $this->reload($forum)->get('field_forum_views_count')->value);
  }

  /**
   * An unknown node id is a 404, not a server error.
   */
  public function testUnknownNodeIsNotFound(): void {
    $ids = \Drupal::entityQuery('node')->accessCheck(FALSE)
      ->sort('nid', 'DESC')->range(0, 1)->execute();
    $nid = (int) reset($ids) + 1000;
    $count = $this->countNodes();

    $this->assertSame(404, $this->patch($nid));
    $this->assertSame($count, $this->countNodes(), 'No node is created.');
  }

  /**
   * A node without the counter field is a 404, and is not saved.
   */
  public function testNodeWithoutCounterIsNotFound(): void {
    $page = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Page without forum counter',
      'status' => NodeInterface::PUBLISHED,
    ]);
    $revision = $page->getRevisionId();
    $changed = $page->getChangedTime();

    $this->assertSame(404, $this->patch((int) $page->id()));
    $page = $this->reload($page);
    $this->assertSame($revision, $page->getRevisionId(), 'The node is not saved.');
    $this->assertSame($changed, $page->getChangedTime(), 'The node is not saved.');
  }

  /**
   * Sends the request of the front and returns the HTTP status.
   */
  protected function patch(int $nid): int {
    return \Drupal::httpClient()->request('PATCH', $this->baseUrl . '/api/_updateNodeViewsCount/' . $nid, [
      'http_errors' => FALSE,
      'headers' => ['Accept' => 'application/json'],
    ])->getStatusCode();
  }

  /**
   * Loads the node again, bypassing the static cache.
   */
  protected function reload(NodeInterface $node): NodeInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('node');
    $storage->resetCache([$node->id()]);
    return $storage->load($node->id());
  }

  /**
   * Number of nodes on the site.
   */
  protected function countNodes(): int {
    return (int) \Drupal::entityQuery('node')->accessCheck(FALSE)->count()->execute();
  }

}
