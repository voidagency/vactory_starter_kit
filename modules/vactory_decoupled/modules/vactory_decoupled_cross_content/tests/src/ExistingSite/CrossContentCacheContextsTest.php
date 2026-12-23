<?php

namespace Drupal\Tests\vactory_decoupled_cross_content\ExistingSite;

use Drupal\Core\Render\Markup;

/**
 * Same cache contexts for the cross content widget on every path.
 *
 * The JSON:API normalization of a block of the widget is cached with
 * VariationCache, its cache redirects built from the cache contexts of the
 * widget. The widget relates to a node (q[entity_id], sent by the sub-request
 * of the block on the page of a node) and fetches its collection, or has no
 * node (the same block in the nodes of a collection) or is nested in a
 * collection being fetched, and is left empty. When the empty value varied by
 * route and the fetched one did not, the two had nothing in common and the
 * pages logged "Trying to overwrite a cache redirect" (Redmine #72635).
 * Requests go through the JSON:API resources, as the front reads them. The
 * cache at stake is the JSON:API normalization cache (jsonapi_normalizations
 * bin, written when the request ends), active on the site even when the
 * render cache is not.
 *
 * @group vactory_decoupled
 */
class CrossContentCacheContextsTest extends CrossContentTestBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'dblog',
    'vactory_decoupled',
    'vactory_cross_content',
    'vactory_decoupled_cross_content',
  ];

  /**
   * Every field of the listed nodes: the block is nested in each of them.
   *
   * {@inheritdoc}
   */
  protected function defaultValue(): array {
    return [
      'resource' => 'node--' . $this->bundle,
      'filters' => [],
    ];
  }

  /**
   * Block on node pages, nested and in a collection: no redirect warning.
   *
   * Node A, a collection of the type with node C (its block, without a node
   * to relate to), node B, then each again: the block is fetched, nested and
   * empty in turn, its normalization cached each time. Node C is not read by
   * itself: it is the one of the collection.
   */
  public function testNoCacheRedirectWarning(): void {
    $block_id = $this->placeCrossContentBlock();
    $a = self::node($this->current);
    $b = self::node($this->others[0]);
    $last_log = $this->lastLogId();

    $expected_a = $this->others;
    $expected_b = self::sorted($this->current, $this->others[1]);
    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame($expected_a, $this->blockNids($a, $block_id), "A, $pass");
      $this->assertSame([[]], $this->collectionBlockNids($block_id), "Collection, $pass");
      $this->assertSame($expected_b, $this->blockNids($b, $block_id), "B, $pass");
    }

    $this->assertSame([], $this->redirectWarnings($last_log));
  }

  /**
   * A node read after a collection of its type keeps its related contents.
   *
   * In the collection, the block of node C has no node to relate to and is
   * empty. Node C read afterwards, by its own resource, lists its related
   * contents: the empty value is not served again (Redmine #72666).
   */
  public function testNodeReadAfterItsCollection(): void {
    $block_id = $this->placeCrossContentBlock();
    $c = self::node($this->others[1]);
    $expected_c = self::sorted($this->current, $this->others[0]);
    // Node A only gives the URL of the resources of the type.
    $this->blockNids(self::node($this->current), $block_id);

    foreach (['cold', 'warm'] as $pass) {
      $this->assertSame([[]], $this->collectionBlockNids($block_id), "Collection, $pass");
      $this->assertSame($expected_c, $this->blockNids($c, $block_id), "C after its collection, $pass");
    }
  }

  /**
   * Collections of the block in the nodes of a collection of the type.
   *
   * @param string $block_id
   *   The id of the block.
   *
   * @return array
   *   For each node of the collection (node C), the sorted node ids of its
   *   cross content collection.
   */
  private function collectionBlockNids(string $block_id): array {
    // The collection of the type: the resource of the last node, its uuid
    // removed, filtered on node C.
    $url = strtok($this->getSession()->getCurrentUrl(), '?');
    $this->drupalGet(substr($url, 0, strrpos($url, '/')) . '?' . http_build_query([
      'filter' => [
        'nid' => [
          'condition' => [
            'path' => 'drupal_internal__nid',
            'operator' => 'IN',
            'value' => [$this->others[1]],
          ],
        ],
      ],
    ]));
    $this->assertSession()->statusCodeEquals(200);
    $json = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $nids = [];
    foreach ($json['data'] ?? [] as $item) {
      $blocks = array_column($item['attributes']['internal_blocks'] ?? [], NULL, 'id');
      $this->assertArrayHasKey($block_id, $blocks, 'Block in the node of the collection.');
      $nids[] = $this->collectionNids($blocks[$block_id]['content']);
    }
    return $nids;
  }

  /**
   * Id of the last dblog entry.
   */
  private function lastLogId(): int {
    return (int) \Drupal::database()->query('SELECT MAX([wid]) FROM {watchdog}')->fetchField();
  }

  /**
   * The cache redirect warnings logged after an entry.
   *
   * @param int $last_log
   *   The id of the last entry before the requests.
   *
   * @return string[]
   *   The messages of the warnings.
   */
  private function redirectWarnings(int $last_log): array {
    $rows = \Drupal::database()->select('watchdog', 'w')
      ->fields('w', ['variables'])
      ->condition('wid', $last_log, '>')
      ->condition('type', 'php')
      ->condition('variables', '%' . \Drupal::database()->escapeLike('cache redirect') . '%', 'LIKE')
      ->execute()
      ->fetchCol();
    return array_map(
      static fn($variables) => strip_tags((string) (unserialize($variables, ['allowed_classes' => [Markup::class]])['@message'] ?? '')),
      $rows
    );
  }

}
