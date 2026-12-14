<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Psr\Log\AbstractLogger;
use Symfony\Component\HttpFoundation\Request;

/**
 * The "q" query parameter as a string (search) or an array (filters).
 *
 * The front search sends ?q=word, the pre-filtered listings ?q[theme]=x.
 * InputBag::all('q') throws "Unexpected value for parameter" on a string:
 * the JSON:API resource of a node answered 400, a listing hook threw
 * (Redmine #72709).
 *
 * @group vactory_decoupled
 */
class QueryParameterQTest extends VactoryExistingSiteBase {

  /**
   * Whether this test installed vactory_news.
   *
   * @var bool
   */
  protected bool $installedNews = FALSE;

  /**
   * Messages logged in this process that mention "Unexpected value".
   *
   * @var string[]
   */
  protected array $unexpected = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $records = &$this->unexpected;
    $logger = new class($records) extends AbstractLogger {

      /**
       * Builds the logger.
       */
      public function __construct(private array &$records) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $text = strtr((string) $message, array_filter($context, 'is_scalar'));
        if (str_contains($text, 'Unexpected value')) {
          $this->records[] = $text;
        }
      }

    };
    \Drupal::service('logger.factory')->addLogger($logger);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Leave the site as it was.
    if ($this->installedNews) {
      \Drupal::service('module_installer')->uninstall(['vactory_news']);
    }
    parent::tearDown();
  }

  /**
   * The metatags of a node over JSON:API, with q as a string or an array.
   */
  public function testNodeMetatags(): void {
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Q metatags ' . $this->randomMachineName(6),
      'status' => 1,
      'moderation_state' => 'published',
    ]);
    $langcode = $node->language()->getId();

    $without = $this->canonicalHref($node, $langcode, []);
    $this->assertNotEmpty($without);
    $this->assertStringNotContainsString('?', $without);

    // Search: the canonical URL is unchanged.
    $this->assertSame($without, $this->canonicalHref($node, $langcode, ['q' => 'word']));
    // Filters: they are still added to the canonical URL.
    $this->assertSame($without . '?theme=x', $this->canonicalHref($node, $langcode, ['q' => ['theme' => 'x']]));
  }

  /**
   * The canonical URL in the metatags of the JSON:API resource of a node.
   */
  protected function canonicalHref($node, string $langcode, array $query): ?string {
    $json = $this->fetchNodeJsonApi($node, $langcode, 200, $query);
    foreach ($json['data']['attributes']['internal_metatag'] ?? [] as $tag) {
      if (($tag['attributes']['rel'] ?? NULL) === 'canonical') {
        return $tag['attributes']['href'];
      }
    }
    return NULL;
  }

  /**
   * A listing through hook_json_api_collection_alter(), as the front reads.
   */
  public function testListingCollectionAlter(): void {
    if (!\Drupal::moduleHandler()->moduleExists('vactory_news')) {
      \Drupal::service('module_installer')->install(['vactory_news']);
      $this->installedNews = TRUE;
    }
    $slug = 'q-' . strtolower($this->randomMachineName(8));
    $term = Term::create([
      'vid' => 'vactory_news_theme',
      'name' => $slug,
      'term_2_slug' => $slug,
    ]);
    $term->save();
    try {
      $without = $this->listingFilters([]);
      // Search: the filters are those of the listing without q.
      $this->assertSame($without, $this->listingFilters(['q' => 'word']));
      // Filters: the theme filter is still applied.
      $filters = $this->listingFilters(['q' => ['theme' => $slug]]);
      $this->assertSame((string) $term->id(), $filters['filter']['internal_category']['condition']['value'] ?? NULL);
      $this->assertSame([], $this->unexpected, 'Nothing logged about "q".');
    }
    finally {
      // Deleted before vactory_news may be uninstalled.
      $term->delete();
    }
  }

  /**
   * The filters of the news listing for a request with the given query.
   */
  protected function listingFilters(array $query): array {
    $request_stack = \Drupal::requestStack();
    $request = Request::create('/fr/actualites', 'GET', $query);
    $request->setSession(\Drupal::request()->getSession());
    $request_stack->push($request);
    try {
      $result = \Drupal::service('vactory_decoupled.jsonapi.generator')->fetch([
        'id' => 'vactory_news_list',
        'resource' => 'node--vactory_news',
        'filters' => [
          'fields[node--vactory_news]=drupal_internal__nid',
          'page[limit]=9',
        ],
      ]);
    }
    finally {
      $request_stack->pop();
    }
    return $result['filters'];
  }

}
