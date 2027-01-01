<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\vactory_decoupled\Controller\DuplicateParagraphController;
use Drupal\vactory_content_sheets\Controller\ContentSheetsController;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The empty queries of hook_next_cache_cleared() are told apart by origin.
 *
 * An empty $query (whole cache) comes from three kinds of calls: the cache
 * rebuild of Drupal (vactory_decoupled_cache_flush()), the paragraph tools of
 * DuplicateParagraphController and the content sheets of
 * vactory_content_sheets (Redmine #73582). clear_next_cache() takes the
 * origin as a fourth argument and passes it to the hook; an implementation
 * with the three first parameters keeps working. The example of
 * vactory_decoupled.api.php is invoked here, with a stub CDN service: it
 * purges everything only on the cache rebuild.
 *
 * @group vactory_decoupled
 * @group legacy
 */
#[RunTestsInSeparateProcesses]
class NextCacheClearedOriginTest extends KernelTestBase {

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
    'file',
    'entity_reference_revisions',
    'dblog',
    'paragraphs',
    'vactory_decoupled_next_cache_test',
    'vactory_decoupled_next_cache_origin_test',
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
    $this->installEntitySchema('paragraph');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'filter', 'node', 'user']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    // The modules are not enabled (their dependencies are heavy): their
    // functions and classes are loaded, as core calls them.
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.api.php';
    require_once dirname(__DIR__, 3) . '/../vactory_content_sheets/vactory_content_sheets.install';
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_content_sheets\\', dirname(__DIR__, 3) . '/../vactory_content_sheets/src');
    // The content sheets table, as its hook_schema() defines it.
    \Drupal::database()->schema()
      ->createTable('vactory_content_sheets', vactory_content_sheets_get_table_schema());
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.example.com');
    $this->setSetting('FRONTEND_CACHE_KEY', 'test-key');
    $handler = HandlerStack::create(new MockHandler(array_fill(0, 10, new Response(200))));
    $handler->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $handler]));
    // The CDN service of the example of vactory_decoupled.api.php.
    $this->container->set('mymodule.cdn', new class () {

      /**
       * Paths purged, 'ALL' for a whole purge.
       *
       * @var array
       */
      public array $purged = [];

      /**
       * Purges one path.
       */
      public function purge(string $path): void {
        $this->purged[] = $path;
      }

      /**
       * Purges the whole cache.
       */
      public function purgeAll(): void {
        $this->purged[] = 'ALL';
      }

    });
  }

  /**
   * Calls recorded by the origin test module.
   */
  protected function originCalls(): array {
    return $this->container->get('state')->get('vactory_decoupled_next_cache_origin_test.calls', []);
  }

  /**
   * The three calls with an empty query are told apart by their origin.
   *
   * The cache rebuild of Drupal, the duplication of a paragraph and a
   * content sheet each call the hook with an empty $query; $origin tells
   * them apart (Redmine #73582).
   */
  public function testEmptyQueryOrigins(): void {
    // The cache rebuild of Drupal.
    vactory_decoupled_cache_flush();

    // The duplication of a paragraph.
    $role = Role::create(['id' => 'editor', 'label' => 'Editor'])
      ->grantPermission('edit content live mode');
    $role->save();
    $account = User::create(['name' => 'editor', 'mail' => 'editor@example.com'])
      ->addRole($role->id());
    $account->save();
    $this->container->get('current_user')->setAccount($account);

    FieldStorageConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'type' => 'entity_reference_revisions',
      'settings' => ['target_type' => 'paragraph'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_paragraphs',
      'entity_type' => 'node',
      'bundle' => 'page',
      'label' => 'Paragraphs',
    ])->save();

    ParagraphsType::create(['id' => 'vactory_component', 'label' => 'Vactory component'])->save();
    $node = Node::create(['type' => 'page', 'title' => 'Page', 'langcode' => 'en']);
    $node->save();
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'parent_id' => $node->id(),
      'parent_type' => 'node',
      'langcode' => 'en',
    ]);
    $paragraph->save();

    // The response of the endpoint is built from the JSON:API generator.
    $this->container->set('vactory_decoupled.jsonapi.generator', new class () {

      /**
       * Fetches the JSON:API data of the response.
       */
      public function fetch(array $config): array {
        return [];
      }

    });

    $request = Request::create('/api/paragraph/duplicate', 'POST', [], [], [], [], json_encode([
      'nid' => $node->id(),
      'paragraph_id' => $paragraph->id(),
      'parent_id' => $node->id(),
      'type' => 'paragraph--vactory_component',
    ]));
    $this->expectDeprecation('The "/api/paragraph/duplicate" route of the "Edit live" mode is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.4.3. Remove the "Edit live" mode from the front (@vactorynext/core 3.4.0). See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md');
    $response = DuplicateParagraphController::create($this->container)->duplicate($request);
    $this->assertSame(200, $response->getStatusCode());

    // A content sheet.
    $request = Request::create('/api/content_sheets/update', 'POST', [], [], [], [], json_encode([
      'key' => 'test_key',
      'langcode' => 'en',
      'content' => 'Hello',
    ]));
    $response = ContentSheetsController::create($this->container)->update($request);
    $this->assertSame(200, $response->getStatusCode());

    $this->assertSame([
      [[], TRUE, NULL, 'cache_rebuild'],
      [[], TRUE, NULL, 'paragraph_duplicate'],
      [[], TRUE, NULL, 'content_sheets'],
    ], $this->originCalls());
  }

  /**
   * An existing implementation with three parameters is called as before.
   */
  public function testThreeParameterImplementation(): void {
    clear_next_cache();

    $this->assertSame([
      [[], TRUE, NULL],
    ], $this->container->get('state')->get('vactory_decoupled_next_cache_test.calls', []));
  }

  /**
   * The example of vactory_decoupled.api.php, with the stub CDN.
   */
  public function testApiExampleCacheRebuild(): void {
    $cdn = $this->container->get('mymodule.cdn');
    // The example, called as the hook is called: with its four arguments.
    // The function comes from vactory_decoupled.api.php, loaded in setUp().
    $example = 'hook_next_cache_cleared';
    $this->assertTrue(function_exists($example));

    // The cache rebuild: the whole cache is purged.
    call_user_func($example, [], TRUE, NULL, 'cache_rebuild');
    $this->assertSame(['ALL'], $cdn->purged);

    // Another empty query (a paragraph, a content sheet, unknown): nothing
    // is purged, the whole purge is reserved to the cache rebuild.
    $cdn->purged = [];
    call_user_func($example, [], TRUE, NULL, 'paragraph_duplicate');
    call_user_func($example, [], TRUE, NULL, 'content_sheets');
    call_user_func($example, [], TRUE, NULL, NULL);
    $this->assertSame([], $cdn->purged);
  }

  /**
   * The example purges a node path, without a whole purge.
   */
  public function testApiExampleNodePath(): void {
    $cdn = $this->container->get('mymodule.cdn');
    $example = 'hook_next_cache_cleared';

    $node = Node::create(['type' => 'page', 'title' => 'Page', 'langcode' => 'en']);
    $node->save();
    call_user_func($example, ['invalidate' => 'router', 'slug' => 'ma-page'], TRUE, $node, NULL);
    $this->assertSame(['/en/ma-page'], $cdn->purged);
  }

}
