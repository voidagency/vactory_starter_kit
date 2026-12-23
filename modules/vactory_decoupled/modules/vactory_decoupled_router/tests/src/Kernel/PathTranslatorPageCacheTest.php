<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\Core\Cache\Cache;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\Core\PageCache\RequestPolicy\NoSessionOpen;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\entity_test\Entity\EntityTestRevPub;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;

/**
 * The answers of /api/router in the page cache (Redmine #71454).
 *
 * The requests go through the HTTP kernel, with the page cache and the
 * dynamic page cache on: core refuses them on the command line, allowed here
 * as for a visitor (only an open session keeps a request out of the page
 * cache). An anonymous answer is served from the page cache, never to a user
 * with a session, nor in another language; an edit of the page refreshes it.
 * A "not found" answer is kept a short time only. An unknown path writes no
 * line in the log.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_router\Controller\PathTranslator
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class PathTranslatorPageCacheTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'file',
    'link',
    'path',
    'path_alias',
    'redirect',
    'serialization',
    'jsonapi',
    'jsonapi_test_resource_type_building',
    'entity_test',
    'language',
    'dblog',
    'page_cache',
    'dynamic_page_cache',
    'vactory_decoupled_router',
    'vactory_decoupled_router_grants_test',
  ];

  /**
   * The page of the tests.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $page;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // Core refuses both caches on the command line: here, only an open
    // session keeps a request out of the page cache, as for a visitor.
    $container->getDefinition('page_cache_request_policy')
      ->setClass(ChainRequestPolicy::class)
      ->setArguments([]);
    $container->register('vactory_decoupled_router_test.no_session_open', NoSessionOpen::class)
      ->addArgument(new Reference('session_configuration'))
      ->addTag('page_cache_request_policy');
    if ($container->hasDefinition('dynamic_page_cache_request_policy')) {
      $container->getDefinition('dynamic_page_cache_request_policy')
        ->setClass(ChainRequestPolicy::class)
        ->setArguments([]);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: found again after the container
    // rebuild only when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    // The controller reads a constant of vactory_decoupled, not installed
    // here for its many dependencies.
    $this->classLoader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 5) . '/src');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('entity_test_revpub');
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'language', 'vactory_decoupled_router']);
    $anonymous = $this->container->get('entity_type.manager')->getStorage('user_role')->load('anonymous');
    $anonymous->grantPermission('access content')->save();

    // English and French, by the prefix of the URL.
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')->set('url.source', 'path_prefix')
      ->set('url.prefixes', ['en' => 'en', 'fr' => 'fr'])->save();
    $this->config('language.types')->set('negotiation.language_interface.enabled', ['language-url' => 0])->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $error_page = Node::create(['type' => 'page', 'title' => 'Not found', 'status' => 1]);
    $error_page->save();
    $login_page = Node::create(['type' => 'page', 'title' => 'Login', 'status' => 1]);
    $login_page->save();
    Route::create([
      'id' => 'error_page',
      'label' => 'Error page',
      'path' => '/node/' . $error_page->id(),
      'alias' => '/error',
    ])->save();
    Route::create([
      'id' => 'account_login',
      'label' => 'Login',
      'path' => '/node/' . $login_page->id(),
      'alias' => '/account/login',
    ])->save();
    $this->page = Node::create(['type' => 'page', 'title' => 'Hello', 'status' => 1, 'langcode' => 'en']);
    $this->page->addTranslation('fr', ['title' => 'Bonjour', 'status' => 1]);
    $this->page->save();
    PathAlias::create([
      'path' => '/node/' . $this->page->id(),
      'alias' => '/hello',
      'langcode' => 'en',
    ])->save();

    // A visitor starts without the messages of the installs, which turn the
    // page cache off; the language services need a second language.
    $this->container->get('messenger')->deleteAll();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
  }

  /**
   * An anonymous answer: computed once, then served by the page cache.
   */
  public function testAnonymousAnswerIsServedFromPageCache(): void {
    $first = $this->translate('/hello');
    $second = $this->translate('/hello');
    $this->assertSame(['MISS', 'HIT'], [$first['cache'], $second['cache']]);
    $this->assertSame($this->page->uuid(), $first['data']['entity']['uuid']);
    $this->assertSame($first['data'], $second['data']);
    // A page lives until it changes.
    $this->assertSame(Cache::PERMANENT, $this->pageCacheItem('/hello')->expire);
  }

  /**
   * A "not found" answer is cached for a short time only.
   *
   * Before, it was kept until the next edit of any page.
   */
  public function testNotFoundIsCachedForShortTime(): void {
    $first = $this->translate('/missing-page');
    $this->assertSame(404, $first['data']['status']);
    // Five minutes: PathTranslator::NOT_FOUND_MAX_AGE.
    $this->assertSame(300, $first['response']->getCacheableMetadata()->getCacheMaxAge());
    $this->assertSame('HIT', $this->translate('/missing-page')['cache']);
    $this->assertSame($first['time'] + 300, $this->pageCacheItem('/missing-page')->expire);
  }

  /**
   * A user with a session never gets the answer kept for the visitors.
   *
   * The visitor without the right to see the entity is sent to the login;
   * the user who may see it gets the entity, in both orders.
   */
  public function testSessionUserIsNotServedTheAnonymousAnswer(): void {
    $config = $this->config('vactory_decoupled_router.settings');
    $config->set('page_entity_types', [...$config->get('page_entity_types'), 'entity_test_revpub'])->save();
    $entity = EntityTestRevPub::create(['name' => 'Members only']);
    $entity->setPublished()->save();
    $path = '/entity_test_revpub/manage/' . $entity->id();
    $other = EntityTestRevPub::create(['name' => 'Members only, too']);
    $other->setPublished()->save();
    $other_path = '/entity_test_revpub/manage/' . $other->id();
    // The first user is the super user: not used.
    $this->createUser();
    $member = $this->createUser(['access content', 'view test entity']);

    // The visitor first.
    $visitor = $this->translate($path);
    $this->assertArrayHasKey('redirect', $visitor['data']);
    $this->assertSame('HIT', $this->translate($path)['cache']);
    $this->setCurrentUser($member);
    foreach ([1, 2] as $attempt) {
      $answer = $this->translate($path, 'en', TRUE);
      $this->assertNotSame('HIT', $answer['cache'], "Request $attempt.");
      $this->assertArrayNotHasKey('redirect', $answer['data'], "Request $attempt.");
      $this->assertSame($entity->uuid(), $answer['data']['entity']['uuid'], "Request $attempt.");
    }

    // The user with a session first: nothing kept for the visitors.
    $this->assertSame($other->uuid(), $this->translate($other_path, 'en', TRUE)['data']['entity']['uuid']);
    $this->setCurrentUser(new AnonymousUserSession());
    $visitor = $this->translate($other_path);
    $this->assertSame('MISS', $visitor['cache']);
    $this->assertArrayHasKey('redirect', $visitor['data']);
  }

  /**
   * The login redirect kept for the visitors never reaches a member.
   *
   * A page kept from the visitors by node grants: the visitor only gets the
   * redirect to the login page, served by the page cache with the tag of the
   * page and the contexts of its access; an account that may view the page
   * gets the page, at every request.
   */
  public function testLoginRedirectIsNotServedToMember(): void {
    $page = Node::create(['type' => 'page', 'title' => 'Members page', 'status' => 1]);
    $page->save();
    $path = '/node/' . $page->id();

    $visitor = $this->translate($path);
    $this->assertSame('MISS', $visitor['cache']);
    $this->assertSame('/en/account/login', $visitor['data']['redirect'][0]['to'] ?? NULL);
    $this->assertArrayNotHasKey('entity', $visitor['data']);
    $cacheability = $visitor['response']->getCacheableMetadata();
    $this->assertContains('node:' . $page->id(), $cacheability->getCacheTags());
    $this->assertContains('user.roles:anonymous', $cacheability->getCacheContexts());
    $this->assertContains('user.node_grants:view', $cacheability->getCacheContexts());
    $this->assertSame(Cache::PERMANENT, $cacheability->getCacheMaxAge());
    $this->assertSame($visitor['data'], $this->translate($path)['data']);
    $this->assertSame('HIT', $this->translate($path)['cache']);

    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content', 'view router test members pages']));
    foreach ([1, 2] as $attempt) {
      $member = $this->translate($path, 'en', TRUE);
      $this->assertNotSame('HIT', $member['cache'], "Request $attempt.");
      $this->assertArrayNotHasKey('redirect', $member['data'], "Request $attempt.");
      $this->assertSame($page->uuid(), $member['data']['entity']['uuid'] ?? NULL, "Request $attempt.");
    }
  }

  /**
   * An edit of the page, or of its alias, refreshes the cached answer.
   */
  public function testEditRefreshesTheAnswer(): void {
    $this->translate('/hello');
    $this->assertSame('HIT', $this->translate('/hello')['cache']);

    $this->page->set('title', 'Hello again')->save();
    $answer = $this->translate('/hello');
    $this->assertSame('MISS', $answer['cache']);
    $this->assertSame('Hello again', $answer['data']['entity']['label']);

    $this->assertSame(404, $this->translate('/hello-new')['data']['status']);
    $aliases = $this->container->get('entity_type.manager')->getStorage('path_alias')->loadByProperties(['alias' => '/hello']);
    $alias = reset($aliases);
    $alias->setAlias('/hello-new')->save();
    $answer = $this->translate('/hello-new');
    $this->assertSame('MISS', $answer['cache']);
    $this->assertSame($this->page->uuid(), $answer['data']['entity']['uuid'] ?? NULL);
    $this->assertNotSame($this->page->uuid(), $this->translate('/hello')['data']['entity']['uuid'] ?? NULL);
  }

  /**
   * Each language has its own answer, for a visitor and for a user.
   */
  public function testLanguagesAreNotMixed(): void {
    $path = '/node/' . $this->page->id();
    foreach ([1, 2] as $attempt) {
      $this->assertSame('Hello', $this->translate($path, 'en')['data']['entity']['label'], "Request $attempt.");
      $this->assertSame('Bonjour', $this->translate($path, 'fr')['data']['entity']['label'], "Request $attempt.");
    }
    $this->assertSame('HIT', $this->translate($path, 'fr')['cache']);

    $this->createUser();
    $this->setCurrentUser($this->createUser(['access content']));
    foreach ([1, 2] as $attempt) {
      $this->assertSame('Bonjour', $this->translate($path, 'fr', TRUE)['data']['entity']['label'], "Request $attempt.");
      $this->assertSame('Hello', $this->translate($path, 'en', TRUE)['data']['entity']['label'], "Request $attempt.");
    }
  }

  /**
   * The preview of a draft is never cached.
   */
  public function testPreviewIsNotCached(): void {
    foreach ([1, 2] as $attempt) {
      $answer = $this->translate('/hello', 'en', FALSE, ['preview' => 1]);
      $this->assertNotSame('HIT', $answer['cache'], "Request $attempt.");
    }
  }

  /**
   * A path that is not a page writes no line in the log.
   *
   * Before, a path of a route without entity (a form, a file) wrote a notice
   * at each request. A missing system route is still logged.
   */
  public function testUnknownPathIsNotLogged(): void {
    foreach (['/missing-page', '/user/login', '/system/files/missing.png', '/.env', '/wp-login.php'] as $path) {
      $this->assertNotSame(200, $this->translate($path)['data']['status'], $path);
    }
    $this->assertSame([], $this->logged());

    Route::load('error_page')->delete();
    $request = Request::create('/en/api/router', 'GET', ['path' => '/another-missing-page', '_format' => 'json']);
    $this->assertSame(404, $this->container->get('http_kernel')->handle($request)->getStatusCode());
    $error = 'System route error_page is not found, or its page is not published. Create one at /admin/config/system/vactory_router';
    $this->assertSame([[(string) RfcLogLevel::ERROR, $error]], $this->logged());
  }

  /**
   * Requests the router as the front does, through the HTTP kernel.
   *
   * @param string $path
   *   The path to translate.
   * @param string $langcode
   *   The language prefix of the request.
   * @param bool $session
   *   Whether the request carries a session cookie, as a connected browser.
   * @param array $query
   *   More query parameters.
   *
   * @return array
   *   The page cache header ('cache'), the decoded answer ('data'), the
   *   response and the request time ('time').
   */
  protected function translate(string $path, string $langcode = 'en', bool $session = FALSE, array $query = []): array {
    $cookies = [];
    if ($session) {
      $session_name = $this->container->get('session_configuration')->getOptions(Request::create('/'))['name'];
      $cookies[$session_name] = 'session-id';
    }
    $request = Request::create("/$langcode/api/router", 'GET', ['path' => $path, '_format' => 'json'] + $query, $cookies);
    // The page cache keeps the cache ID of its first request: each request
    // of a site has its own.
    (fn() => $this->cid = NULL)->call($this->container->get('http_middleware.page_cache'));
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('http_kernel')->terminate($request, $response);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return [
      'cache' => (string) $response->headers->get('X-Drupal-Cache'),
      'data' => json_decode((string) $response->getContent(), TRUE),
      'response' => $response,
      'time' => (int) $request->server->get('REQUEST_TIME'),
    ];
  }

  /**
   * The page cache item of an anonymous English request of the router.
   */
  protected function pageCacheItem(string $path): object {
    $request = Request::create('/en/api/router', 'GET', ['path' => $path, '_format' => 'json']);
    $cid = $request->getSchemeAndHttpHost() . $request->getRequestUri() . ':json';
    $item = $this->container->get('cache.page')->get($cid, TRUE);
    $this->assertIsObject($item, "Page cache item of $path.");
    return $item;
  }

  /**
   * Severity and message of the lines logged by the router.
   */
  protected function logged(): array {
    $lines = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['severity', 'message'])
      ->condition('type', 'vactory_decoupled_router')
      ->orderBy('wid')
      ->execute()
      ->fetchAll();
    return array_map(fn($line) => [(string) $line->severity, $line->message], $lines);
  }

}
