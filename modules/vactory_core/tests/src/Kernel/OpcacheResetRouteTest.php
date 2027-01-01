<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\Services\OpcacheResetter;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route that resets OPcache during a deployment (Redmine #73647).
 *
 * Each request goes through the HTTP kernel of the site: routing, the
 * maintenance mode subscriber, the access check of the token, then the
 * controller. Only the OPcache functions are replaced: the test runs in the
 * CLI, where OPcache is usually off.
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
   * What the replaced opcache_reset() returns; NULL: OPcache is off.
   */
  private ?bool $resetResult = TRUE;

  /**
   * Number of calls to the replaced opcache_reset().
   */
  private int $resetCalls = 0;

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
    $path = $this->newPath();
    $this->assertMatchesRegularExpression('#^/vactory-core/opcache-reset/[A-Za-z0-9_-]{43}$#', $path);

    $response = $this->post($path);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['status' => 'ok'], json_decode($response->getContent(), TRUE));
    $this->assertSame(1, $this->resetCalls);

    $again = $this->post($path);
    $this->assertSame(403, $again->getStatusCode(), 'A used token is refused.');
    $this->assertStringNotContainsString('status', $again->getContent());
    $this->assertSame(1, $this->resetCalls, 'OPcache is not reset again.');
  }

  /**
   * OPcache off, or the reset refused by opcache.restrict_api.
   */
  public function testAbsentAndRefused(): void {
    $this->resetResult = NULL;
    $response = $this->post($this->newPath());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['status' => 'absent'], json_decode($response->getContent(), TRUE));
    $this->assertSame(0, $this->resetCalls, 'opcache_reset() is not called when OPcache is off.');

    $this->resetResult = FALSE;
    $response = $this->post($this->newPath());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['status' => 'refused'], json_decode($response->getContent(), TRUE));
  }

  /**
   * A token is valid five minutes, then refused, and deleted on first use.
   */
  public function testExpiredToken(): void {
    $state = $this->container->get('state');
    $path = $this->newPath();
    $pending = $state->get('vactory_core.opcache_reset_tokens');
    $this->assertCount(1, $pending);
    $this->assertEqualsWithDelta(time() + 300, $pending[0]['expires'], 5, 'Valid five minutes.');

    // Five minutes later.
    $pending[0]['expires'] = time() - 1;
    $state->set('vactory_core.opcache_reset_tokens', $pending);
    $this->assertSame(403, $this->post($path)->getStatusCode());
    $this->assertSame(0, $this->resetCalls);
    $this->assertSame([], $state->get('vactory_core.opcache_reset_tokens'), 'An expired token is deleted.');
  }

  /**
   * Wrong, malformed or missing tokens; GET.
   */
  public function testWrongToken(): void {
    $path = $this->newPath();
    $wrong = substr($path, 0, -1) . (str_ends_with($path, 'A') ? 'B' : 'A');
    $this->assertSame(403, $this->post($wrong)->getStatusCode());
    $this->assertSame(0, $this->resetCalls);
    $this->assertCount(1, $this->container->get('state')->get('vactory_core.opcache_reset_tokens'), 'A wrong token does not consume the pending one.');

    // In a Kernel test, all requests share one process, and a POST handled
    // after an error page (403, 404) answered 405: the pending token is
    // checked in State above, and OpcacheResetTest uses it over HTTP after
    // a wrong token. On a site, each request has its own process.
    $this->assertSame(404, $this->post('/vactory-core/opcache-reset/not.a.token')->getStatusCode());
    $this->assertSame(404, $this->post('/vactory-core/opcache-reset/')->getStatusCode());
    $this->assertSame(405, $this->handle(Request::create($path))->getStatusCode(), 'GET is not allowed.');
    $this->assertSame(0, $this->resetCalls);
  }

  /**
   * Several tokens can wait at once (one per server, or before and after).
   */
  public function testSeveralPendingTokens(): void {
    $first = $this->newPath();
    $second = $this->newPath();
    $this->assertNotSame($first, $second);
    $this->assertSame(200, $this->post($second)->getStatusCode());
    $this->assertSame(200, $this->post($first)->getStatusCode());
    $this->assertSame(2, $this->resetCalls);
  }

  /**
   * Only a fingerprint of the token is stored.
   */
  public function testTokenIsNotStored(): void {
    $path = $this->newPath();
    $token = substr($path, strrpos($path, '/') + 1);
    $stored = serialize($this->container->get('state')->get('vactory_core.opcache_reset_tokens'));
    $this->assertStringNotContainsString($token, $stored);
  }

  /**
   * The route answers while the site is in maintenance mode.
   */
  public function testMaintenanceMode(): void {
    // The answer to other pages (503) is checked over HTTP by
    // OpcacheResetTest: rendering the maintenance page needs a full site.
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    $response = $this->post($this->newPath());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame(['status' => 'ok'], json_decode($response->getContent(), TRUE));
  }

  /**
   * The answer is never cached.
   */
  public function testResponseIsNotCacheable(): void {
    $response = $this->post($this->newPath());
    $cache_control = (string) $response->headers->get('Cache-Control');
    $this->assertStringContainsString('no-store', $cache_control);
    $this->assertStringContainsString('max-age=0', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
    $route = $this->container->get('router.route_provider')->getRouteByName('vactory_core.opcache_reset');
    $this->assertTrue($route->getOption('no_cache'));
    $this->assertTrue($route->getOption('_maintenance_access'));
    $this->assertSame(['POST'], $route->getMethods());
  }

  /**
   * Generates a token as the Drush command does, returns the path.
   */
  private function newPath(): string {
    return $this->container->get('vactory_core.opcache_reset_tokens')->path(
      $this->container->get('vactory_core.opcache_reset_tokens')->generate()
    );
  }

  /**
   * POSTs to a path of the site.
   */
  private function post(string $path): Response {
    return $this->handle(Request::create($path, 'POST'));
  }

  /**
   * Handles a request by the HTTP kernel of the site.
   */
  private function handle(Request $request): Response {
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('http_kernel')->terminate($request, $response);
    return $response;
  }

}
