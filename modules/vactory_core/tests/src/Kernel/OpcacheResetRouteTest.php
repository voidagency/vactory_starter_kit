<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\State\StateInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\Controller\OpcacheResetController;
use Drupal\vactory_core\Services\OpcacheResetter;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route that resets OPcache during a deployment (Redmine #73647).
 *
 * Each request goes through the HTTP kernel of the site: routing, the
 * maintenance mode subscriber, then the controller, which uses the token.
 * Only the OPcache functions are replaced: the test runs in the CLI, where
 * OPcache is usually off. Every log entry of the requests is kept, to check
 * that no token reaches the logs.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class OpcacheResetRouteTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test calls a
   * route, it does not check config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Path of the route.
   */
  private const PATH = '/vactory-core/opcache-reset';

  /**
   * Header that carries the token.
   */
  private const HEADER = 'X-Vactory-Opcache-Token';

  /**
   * Collection of the pending tokens.
   */
  private const COLLECTION = 'vactory_core.opcache_reset';

  /**
   * What the replaced opcache_reset() returns; NULL: OPcache is off.
   */
  private ?bool $resetResult = TRUE;

  /**
   * Number of calls to the replaced opcache_reset().
   */
  private int $resetCalls = 0;

  /**
   * Log entries of the test: channel, message and context, as text.
   *
   * @var string[]
   */
  public array $logs = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies(['vactory_core']);

    $test = $this;
    $this->container->set('vactory_core.opcache_resetter', new class($test) extends OpcacheResetter {

      public function __construct(private readonly OpcacheResetRouteTest $test) {}

      /**
       * {@inheritdoc}
       */
      protected function isEnabled(): bool {
        return $this->test->opcacheResult() !== NULL;
      }

      /**
       * {@inheritdoc}
       */
      protected function callReset(): bool {
        return (bool) $this->test->opcacheResult(TRUE);
      }

    });

    $this->container->get('logger.factory')->addLogger(new class($test) implements LoggerInterface {

      use RfcLoggerTrait;

      public function __construct(private readonly OpcacheResetRouteTest $test) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->test->logs[] = ($context['channel'] ?? '') . ' ' . $message . ' ' . json_encode(array_filter($context, 'is_scalar'));
      }

    });
  }

  /**
   * Returns the result of the replaced opcache_reset(), counts the calls.
   *
   * @internal
   */
  public function opcacheResult(bool $call = FALSE): ?bool {
    if ($call) {
      $this->resetCalls++;
    }
    return $this->resetResult;
  }

  /**
   * A token resets OPcache once, then is refused.
   */
  public function testTokenIsUsedOnce(): void {
    $token = $this->newToken();
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);

    $this->assertAnswer('ok', $this->post($token));
    $this->assertSame(1, $this->resetCalls);

    $again = $this->post($token);
    $this->assertSame(403, $again->getStatusCode(), 'A used token is refused.');
    $this->assertSame(['status' => 'denied'], json_decode($again->getContent(), TRUE));
    $this->assertSame(1, $this->resetCalls, 'OPcache is not reset again.');
  }

  /**
   * OPcache off, or the reset refused by opcache.restrict_api.
   */
  public function testAbsentAndRefused(): void {
    $this->resetResult = NULL;
    $this->assertAnswer('absent', $this->post($this->newToken()));
    $this->assertSame(0, $this->resetCalls, 'opcache_reset() is not called when OPcache is off.');

    $this->resetResult = FALSE;
    $this->assertAnswer('refused', $this->post($this->newToken()));
  }

  /**
   * A token is valid two minutes, then refused.
   */
  public function testExpiredToken(): void {
    $token = $this->newToken();
    $expire = $this->container->get('database')->select('key_value_expire', 'k')
      ->fields('k', ['expire'])
      ->condition('collection', self::COLLECTION)
      ->execute()->fetchCol();
    $this->assertCount(1, $expire);
    // The store counts from the request time, fixed when the test began: a
    // loaded machine can be seconds past it.
    $request_time = $this->container->get('datetime.time')->getRequestTime();
    $this->assertSame($request_time + 120, (int) $expire[0], 'Valid two minutes.');

    // Two minutes later.
    $this->container->get('database')->update('key_value_expire')
      ->fields(['expire' => time() - 1])
      ->condition('collection', self::COLLECTION)
      ->execute();
    $this->assertSame(403, $this->post($token)->getStatusCode());
    $this->assertSame(0, $this->resetCalls);
  }

  /**
   * Wrong, malformed or missing tokens; GET.
   */
  public function testWrongToken(): void {
    $token = $this->newToken();
    $wrong = substr($token, 0, -1) . (str_ends_with($token, 'A') ? 'B' : 'A');
    foreach ([$wrong, 'short', $token . 'x', str_repeat('.', 43), NULL] as $value) {
      $response = $this->post($value);
      $this->assertSame(403, $response->getStatusCode(), (string) $value);
      $this->assertSame(['status' => 'denied'], json_decode($response->getContent(), TRUE));
    }
    $this->assertSame(0, $this->resetCalls);

    // A wrong token does not consume the pending token.
    $this->assertSame(200, $this->post($token)->getStatusCode());

    // Last: in a Kernel test, all requests share one process, and a POST
    // handled after an error page (404, 405) answered 405. On a site, each
    // request has its own process; OpcacheResetTest checks GET over HTTP.
    $get = Request::create(self::PATH);
    $get->headers->set(self::HEADER, $this->newToken());
    $this->assertSame(405, $this->handle($get)->getStatusCode(), 'GET is not allowed.');
    $this->assertSame(1, $this->resetCalls);
  }

  /**
   * A wrong token writes nothing and clears no cache (review C1).
   */
  public function testWrongTokenKeepsTheStateCache(): void {
    $state = $this->container->get('state');
    $state->get('system.cron_last');
    $state->destruct();
    $cache = $this->container->get('cache.bootstrap');
    $this->assertNotFalse($cache->get('state'), 'The cache of State is filled.');

    $tokens = $this->container->get('vactory_core.opcache_reset_tokens');
    $this->assertFalse($tokens->consume(str_repeat('A', 43)));
    $this->assertNotFalse($cache->get('state'), 'A wrong token leaves the cache of State.');
  }

  /**
   * Two tokens drawn at the same time both stay valid, once each (C2).
   *
   * Two deployment hosts may run the Drush command at once. The second
   * drawing runs while the first is between its read of State and its write,
   * as two processes would. A storage without a shared read-modify-write
   * has nothing to interleave: the second drawing then runs after.
   */
  public function testInterleavedTokens(): void {
    $real = $this->container->get('state');
    $second = $this->container->get('vactory_core.opcache_reset_tokens');
    $other_token = NULL;
    $interleave = function () use ($second, &$other_token) {
      $other_token ??= $second->generate();
    };
    $this->container->set('state', $this->interleavingState($real, $interleave));
    $this->container->set('vactory_core.opcache_reset_tokens', NULL);
    $first = $this->container->get('vactory_core.opcache_reset_tokens');
    $token = $first->generate();
    $this->container->set('state', $real);
    $interleave();

    $this->assertNotSame($token, $other_token);
    $this->assertTrue($second->consume($token));
    $this->assertTrue($second->consume($other_token));
    $this->assertFalse($second->consume($token), 'A token passes once.');
    $this->assertFalse($second->consume($other_token), 'A token passes once.');
  }

  /**
   * A refusal is a small JSON answer: no HTML page, no access denied log.
   */
  public function testRefusalIsLight(): void {
    $response = $this->post(str_repeat('A', 43));
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame('{"status":"denied"}', $response->getContent(), 'A refusal gives no release.');
    $this->assertStringContainsString('application/json', (string) $response->headers->get('Content-Type'));
    $this->assertStringNotContainsString('<html', $response->getContent());
    $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
    $this->assertSame([], preg_grep('/^access denied /', $this->logs));
  }

  /**
   * No log entry contains a token, whatever the request (review C3).
   */
  public function testTokensAreNotLogged(): void {
    $tokens = [];
    $tokens[] = $token = $this->newToken();
    $this->assertSame(200, $this->post($token)->getStatusCode());
    $this->post($token);
    $tokens[] = $token = $this->newToken();
    $this->resetResult = FALSE;
    $this->post($token);
    $tokens[] = str_repeat('B', 43);
    $this->post(str_repeat('B', 43));
    // Other methods, last (see testWrongToken()).
    $tokens[] = $token = $this->newToken();
    foreach (['GET', 'PUT'] as $method) {
      $request = Request::create(self::PATH, $method);
      $request->headers->set(self::HEADER, $token);
      $this->handle($request);
    }
    $this->assertNotEmpty($this->logs, 'The requests wrote log entries.');
    foreach ($tokens as $value) {
      $this->assertSame([], preg_grep('/' . preg_quote($value, '/') . '/', $this->logs));
    }
  }

  /**
   * Only a fingerprint of the token is stored.
   */
  public function testTokenIsNotStored(): void {
    $token = $this->newToken();
    $stored = $this->container->get('database')->select('key_value_expire', 'k')
      ->fields('k', ['name', 'value'])
      ->condition('collection', self::COLLECTION)
      ->execute()->fetchAll();
    $this->assertCount(1, $stored);
    $this->assertStringNotContainsString($token, serialize($stored));
  }

  /**
   * The route answers while the site is in maintenance mode.
   */
  public function testMaintenanceMode(): void {
    // The answer to other pages (503) is checked over HTTP by
    // OpcacheResetTest: rendering the maintenance page needs a full site.
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $this->assertAnswer('ok', $this->post($this->newToken()));
  }

  /**
   * The answer is never cached.
   */
  public function testResponseIsNotCacheable(): void {
    $response = $this->post($this->newToken());
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('no-store', $cache_control);
    $this->assertStringContainsString('max-age=0', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
    $route = $this->container->get('router.route_provider')->getRouteByName('vactory_core.opcache_reset');
    $this->assertSame(self::PATH, $route->getPath());
    $this->assertTrue($route->getOption('no_cache'));
    $this->assertTrue($route->getOption('_maintenance_access'));
    $this->assertSame(['POST'], $route->getMethods());
  }

  /**
   * The release is the real application root, links resolved.
   *
   * Capistrano layout: releases/<time> holds composer.json and web/, and the
   * "current" link points to it. The web server finds Drupal through
   * current/web; the answer names releases/<time>. A Drupal root that holds
   * composer.json is its own application root.
   */
  public function testApplicationRootResolvesLinks(): void {
    $base = $this->root . '/' . $this->siteDirectory . '/deploy';
    $release = $base . '/releases/20270101120000';
    mkdir($release . '/web', 0777, TRUE);
    touch($release . '/composer.json');
    symlink($release, $base . '/current');
    $real = realpath($release);

    $this->assertSame($real, OpcacheResetController::applicationRoot($base . '/current/web'));
    $this->assertSame($real, OpcacheResetController::applicationRoot($base . '/current'));
    $this->assertSame($real, OpcacheResetController::applicationRoot($base . '/current/web/../web/.'));

    mkdir($base . '/legacy/core', 0777, TRUE);
    touch($base . '/legacy/composer.json');
    touch($base . '/composer.json');
    $this->assertSame(realpath($base . '/legacy'), OpcacheResetController::applicationRoot($base . '/legacy'), 'A Drupal root that holds composer.json.');
    unlink($base . '/composer.json');

    mkdir($base . '/bare/web', 0777, TRUE);
    $this->assertSame(realpath($base . '/bare/web'), OpcacheResetController::applicationRoot($base . '/bare/web/.'), 'Without composer.json: the real Drupal root.');
  }

  /**
   * Checks a 200 answer: its status, and the release that answered.
   */
  private function assertAnswer(string $status, Response $response): void {
    $this->assertSame(200, $response->getStatusCode());
    $body = json_decode($response->getContent(), TRUE);
    $this->assertSame(['status', 'release'], array_keys($body ?? []), $response->getContent());
    $this->assertSame($status, $body['status']);
    $release = $body['release'];
    $this->assertIsString($release);
    $this->assertStringStartsWith('/', $release, 'An absolute path.');
    $this->assertSame(realpath($release), $release, 'A real path, without link nor dot.');
    $this->assertFileExists($release . '/composer.json', 'The application root.');
    $this->assertStringContainsString('"release":"' . $release . '"', $response->getContent(), 'Slashes are not escaped.');
  }

  /**
   * Draws a token as the Drush command does.
   */
  private function newToken(): string {
    return $this->container->get('vactory_core.opcache_reset_tokens')->generate();
  }

  /**
   * POSTs to the route, with the token in its header.
   */
  private function post(?string $token): Response {
    $request = Request::create(self::PATH, 'POST');
    if ($token !== NULL) {
      $request->headers->set(self::HEADER, $token);
    }
    return $this->handle($request);
  }

  /**
   * Handles a request by the HTTP kernel of the site.
   */
  private function handle(Request $request): Response {
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('http_kernel')->terminate($request, $response);
    return $response;
  }

  /**
   * State that runs $between after each read, before returning the value.
   */
  private function interleavingState(StateInterface $real, \Closure $between): StateInterface {
    return new class($real, $between) implements StateInterface {

      public function __construct(
        private readonly StateInterface $real,
        private readonly \Closure $between,
      ) {}

      /**
       * {@inheritdoc}
       */
      public function get($key, $default = NULL) {
        $this->real->resetCache();
        $value = $this->real->get($key, $default);
        ($this->between)();
        return $value;
      }

      /**
       * {@inheritdoc}
       */
      public function getMultiple(array $keys) {
        return $this->real->getMultiple($keys);
      }

      /**
       * {@inheritdoc}
       */
      public function set($key, $value) {
        $this->real->set($key, $value);
      }

      /**
       * {@inheritdoc}
       */
      public function setMultiple(array $data) {
        $this->real->setMultiple($data);
      }

      /**
       * {@inheritdoc}
       */
      public function delete($key) {
        $this->real->delete($key);
      }

      /**
       * {@inheritdoc}
       */
      public function deleteMultiple(array $keys) {
        $this->real->deleteMultiple($keys);
      }

      /**
       * {@inheritdoc}
       */
      public function resetCache() {
        // The read above already does it.
      }

      /**
       * {@inheritdoc}
       */
      public function getValuesSetDuringRequest(string $key): ?array {
        return $this->real->getValuesSetDuringRequest($key);
      }

    };
  }

}
