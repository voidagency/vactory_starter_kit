<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Modules act after a purge of the Next cache (Redmine #72009).
 *
 * Projects patched vactory_decoupled.module to purge their CDN next to the
 * Next cache; the patch stopped applying when the purge changed (#71136).
 * hook_next_cache_cleared() is invoked by clear_next_cache(), with what was
 * cleared, the result and the node. The save of a node goes through the
 * hook_entity_update() implementation of vactory_decoupled; the front is a
 * mocked HTTP client.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class NextCacheClearedHookTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'path_alias',
    'vactory_decoupled_next_cache_test',
  ];

  /**
   * Requests sent to the front.
   *
   * @var array
   */
  protected array $requests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'filter', 'node']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // The module is not enabled (its dependencies are heavy): its hooks and
    // functions are loaded, and its hook_entity_update() is called as core
    // calls it.
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.example.com');
    $this->setSetting('FRONTEND_CACHE_KEY', 'test-key');
    $handler = HandlerStack::create(new MockHandler(array_fill(0, 10, new Response(200))));
    $handler->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $handler]));
  }

  /**
   * Calls recorded by the test module.
   */
  protected function calls(): array {
    return $this->container->get('state')->get('vactory_decoupled_next_cache_test.calls', []);
  }

  /**
   * Saving a node: the hook gets the node entry, then its path.
   */
  public function testNodeSave(): void {
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'langcode' => 'en']);
    $node->save();

    vactory_decoupled_entity_update($node);

    $this->assertSame([
      [['id' => $node->id(), 'langcode' => 'en', 'invalidate' => 'node'], TRUE, $node->id()],
      // Path of the node: its alias, here its system path (no alias).
      [['invalidate' => 'router', 'slug' => 'node/' . $node->id()], TRUE, $node->id()],
    ], $this->calls());
    $this->assertCount(2, $this->requests);
  }

  /**
   * A failing implementation is logged; the save of the node goes on.
   */
  public function testFailingImplementation(): void {
    $this->container->get('state')->set('vactory_decoupled_next_cache_test.fail', TRUE);
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'langcode' => 'en']);
    $node->save();

    $this->assertTrue(clear_next_cache(['invalidate' => 'node'], $node));
    $this->assertCount(1, $this->calls());
  }

  /**
   * The whole cache: empty query, no entity; a failed purge is told too.
   */
  public function testWholeCacheAndFailure(): void {
    clear_next_cache();
    $this->setSetting('FRONTEND_CACHE_KEY', '');
    clear_next_cache(['invalidate' => 'translation']);

    $this->assertSame([
      [[], TRUE, NULL],
      [['invalidate' => 'translation'], FALSE, NULL],
    ], $this->calls());
  }

}
