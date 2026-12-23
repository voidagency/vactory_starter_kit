<?php

namespace Drupal\Tests\vactory_sso\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\oauth_login_oauth2\UserResource;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\User;
use Drupal\vactory_sso\HttpClientMiddleware\UserinfoCaptureMiddleware;
use Drupal\vactory_sso\NestedAttribute;
use Drupal\vactory_sso\UnverifiedEmailTracker;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the Keycloak attribute mapping done at SSO login.
 *
 * The userinfo call is made by the contrib module itself
 * (UserResource::getResourceOwner()) through the Drupal HTTP client, against
 * a mocked identity provider.
 *
 * @group vactory_sso
 */
#[RunTestsInSeparateProcesses]
class UserLoginMappingTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * Userinfo endpoint of the mocked identity provider.
   */
  private const USERINFO = 'https://idp.example.com/realms/test/protocol/openid-connect/userinfo';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'oauth_login_oauth2',
    'vactory_sso',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The handler stack is private in core; the test swaps its handler for
    // a mocked identity provider, behind the middlewares of the site.
    if ($container->hasDefinition('http_handler_stack')) {
      $container->getDefinition('http_handler_stack')->setPublic(TRUE);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: its config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->config('vactory_sso.settings')
      ->set('max_attr_count', 2)
      ->set('vactory_sso_drupal_user_attr_1', 'timezone')
      ->set('vactory_sso_keycloak_user_attr_1', 'attributes.timezone')
      ->set('vactory_sso_drupal_user_attr_2', 'init')
      ->set('vactory_sso_keycloak_user_attr_2', 'email')
      ->save();
    $this->config('oauth_login_oauth2.settings')
      ->set('miniorange_auth_client_user_info_ep', self::USERINFO)
      ->set('miniorange_oauth_client_email_attr_val', 'email')
      ->save();
    $this->setCurrentRoute(UserinfoCaptureMiddleware::CALLBACK_ROUTES[0]);
  }

  /**
   * Makes the given route the current one, as for a routed request.
   */
  private function setCurrentRoute(string $route_name): void {
    $request = Request::create('/mo_callback');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, $route_name);
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/mo_callback'));
    // A routed request always has a session (DrupalKernel::preHandle()); the
    // tear down of Drupal 11 clears the session of the current request.
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Makes the Drupal HTTP client answer with the given responses.
   */
  private function mockIdentityProvider(Response ...$responses): void {
    $this->container->get('http_handler_stack')->setHandler(new MockHandler($responses));
  }

  /**
   * Claims of the test user, as returned by Keycloak.
   */
  private function claims(): array {
    return [
      'sub' => 'f3c1',
      'email' => 'jane@example.com',
      'email_verified' => TRUE,
      'attributes' => ['timezone' => ['Africa/Casablanca']],
    ];
  }

  /**
   * Mapped attributes of the userinfo response are copied to the user.
   *
   * @dataProvider providerCallbackRoutes
   */
  public function testMappingOnLogin(string $route): void {
    $this->setCurrentRoute($route);
    $this->mockIdentityProvider(new Response(200, ['Content-Type' => 'application/json'], json_encode($this->claims())));
    $account = $this->createUser();

    // The contrib module still reads the whole, untouched response.
    $resource_owner = UserResource::getResourceOwner(self::USERINFO, 'access-token');
    $this->assertSame($this->claims(), $resource_owner);

    vactory_sso_user_login($account);

    $user = User::load($account->id());
    $this->assertSame('Africa/Casablanca', $user->getTimeZone());
    $this->assertSame('jane@example.com', $user->getInitialEmail());
    // The claims are used once and not kept.
    $this->assertNull($this->container->get('vactory_sso.userinfo_collector')->get());
    // No write to the configuration of the contrib module any more.
    $this->assertNull($this->config('oauth_login_oauth2.settings')->get('oauth_login_oauth2_free_users'));
  }

  /**
   * Both SSO return addresses: /mo_callback (3.x) and /mo_login (2.x).
   */
  public static function providerCallbackRoutes(): array {
    return [
      '/mo_callback' => ['oauth_login_oauth2.mo_login'],
      '/mo_login' => ['vactory_sso.mo_login'],
    ];
  }

  /**
   * The 2.x return address runs the SSO callback of the contrib module.
   *
   * Existing sites keep /mo_login as stored return address, the one allowed
   * on their identity provider.
   */
  public function testLegacyReturnAddress(): void {
    $this->container->get('router.builder')->rebuild();
    $provider = $this->container->get('router.route_provider');
    $callback = $provider->getRouteByName('oauth_login_oauth2.mo_login');
    $this->assertSame('/mo_callback', $callback->getPath());

    $match = $this->container->get('router.no_access_checks')->match('/mo_login');
    $this->assertSame('vactory_sso.mo_login', $match[RouteObjectInterface::ROUTE_NAME]);
    $this->assertSame($callback->getDefault('_controller'), $match['_controller']);
    $this->assertSame($callback->getRequirements(), $match[RouteObjectInterface::ROUTE_OBJECT]->getRequirements());
  }

  /**
   * Logins refused for an unverified email are recorded and reported.
   *
   * @dataProvider providerEmailVerified
   */
  public function testUnverifiedEmailRecorded(array $claims, bool $trust, ?string $expected_claim): void {
    $this->config('oauth_login_oauth2.settings')
      ->set('miniorange_oauth_client_trust_unverified_email', $trust)
      ->save();
    $response = new Response(200, ['Content-Type' => 'application/json'], json_encode($claims));
    $this->mockIdentityProvider($response, clone $response);
    $this->createUser([], NULL, FALSE, ['mail' => 'jane@example.com']);
    $this->setCurrentRoute('vactory_sso.mo_login');

    UserResource::getResourceOwner(self::USERINFO, 'access-token');
    UserResource::getResourceOwner(self::USERINFO, 'access-token');

    $tracker = $this->container->get('vactory_sso.unverified_email_tracker');
    $this->container->get('module_handler')->loadInclude('vactory_sso', 'install');
    $requirement = vactory_sso_requirements('runtime')['vactory_sso_unverified_email'];
    if ($expected_claim === NULL) {
      $this->assertSame([], $tracker->all());
      $this->assertSame(REQUIREMENT_OK, $requirement['severity']);
      return;
    }
    $entries = $tracker->all();
    $this->assertSame(['jane@example.com'], array_keys($entries));
    $this->assertSame(2, $entries['jane@example.com']['count']);
    $this->assertSame($expected_claim, $entries['jane@example.com']['claim']);
    $this->assertSame(REQUIREMENT_WARNING, $requirement['severity']);
    $this->assertStringContainsString('1 address refused', (string) $requirement['value']);

    $tracker->reset();
    $this->assertSame([], $tracker->all());
  }

  /**
   * Claims and setting, and the email_verified value recorded, if any.
   */
  public static function providerEmailVerified(): array {
    $claims = ['sub' => 'f3c1', 'email' => 'Jane@Example.com'];
    return [
      'verified' => [$claims + ['email_verified' => TRUE], FALSE, NULL],
      'verified, as a string' => [
        $claims + ['email_verified' => 'true'],
        FALSE,
        NULL,
      ],
      'not verified' => [
        $claims + ['email_verified' => FALSE],
        FALSE,
        'false',
      ],
      'not verified, trust setting on' => [
        $claims + ['email_verified' => FALSE],
        TRUE,
        'false',
      ],
      'claim absent' => [$claims, FALSE, 'absent'],
      'claim absent, trust setting on' => [$claims, TRUE, NULL],
    ];
  }

  /**
   * Only the userinfo response of the SSO callback is captured.
   *
   * @dataProvider providerIgnoredResponses
   */
  public function testIgnoredResponses(string $route, string $url, int $status, array $body): void {
    $this->setCurrentRoute($route);
    $this->mockIdentityProvider(new Response($status, ['Content-Type' => 'application/json'], json_encode($body)));
    $account = $this->createUser();
    $account->set('init', 'before@example.com')->save();

    $this->container->get('http_client')->request('GET', $url, ['http_errors' => FALSE]);
    $this->assertNull($this->container->get('vactory_sso.userinfo_collector')->get());

    $this->setCurrentRoute(UserinfoCaptureMiddleware::CALLBACK_ROUTES[0]);
    vactory_sso_user_login($account);
    $this->assertSame('before@example.com', User::load($account->id())->getInitialEmail());
  }

  /**
   * Responses that must not be taken as the resource owner.
   */
  public static function providerIgnoredResponses(): array {
    $claims = ['email' => 'jane@example.com'];
    $callback = UserinfoCaptureMiddleware::CALLBACK_ROUTES[0];
    return [
      'other route' => ['user.login', self::USERINFO, 200, $claims],
      'other URL' => [
        $callback,
        'https://idp.example.com/other',
        200,
        $claims,
      ],
      'error status' => [$callback, self::USERINFO, 401, $claims],
      'error body' => [
        $callback,
        self::USERINFO,
        200,
        ['error' => 'invalid_token'],
      ],
    ];
  }

  /**
   * Without userinfo response the user is left untouched.
   */
  public function testLoginWithoutResourceOwner(): void {
    $account = $this->createUser();
    $account->set('init', 'before@example.com')->save();
    vactory_sso_user_login($account);
    $this->assertSame('before@example.com', User::load($account->id())->getInitialEmail());
  }

  /**
   * Nested attribute lookup rules.
   */
  public function testNestedAttribute(): void {
    $resource = [
      'a' => ['b' => 'x', 'list' => ['first', 'second']],
      'zero' => [0],
    ];
    $this->assertSame('x', NestedAttribute::get($resource, 'a.b'));
    $this->assertSame('first', NestedAttribute::get($resource, 'a.list'));
    $this->assertSame(0, NestedAttribute::get($resource, 'zero'));
    $this->assertNull(NestedAttribute::get($resource, 'a'), 'Associative value.');
    $this->assertNull(NestedAttribute::get(['empty' => []], 'empty'));
    $this->assertFalse(NestedAttribute::get(['flag' => FALSE], 'flag'));
    $this->assertSame('', NestedAttribute::get(['blank' => ''], 'blank'));
    $this->assertNull(NestedAttribute::get($resource, 'a.missing'));
    $this->assertNull(NestedAttribute::get($resource, ''));
    $this->assertNull(NestedAttribute::get($resource, 'a.b.c'), 'Walks through a scalar.');

    $this->assertTrue(NestedAttribute::exists($resource, 'a.b'));
    $this->assertTrue(NestedAttribute::exists($resource, 'a'), 'Associative value.');
    $this->assertTrue(NestedAttribute::exists(['empty' => []], 'empty'));
    $this->assertTrue(NestedAttribute::exists(['null' => NULL], 'null'));
    $this->assertFalse(NestedAttribute::exists($resource, 'a.missing'));
    $this->assertFalse(NestedAttribute::exists($resource, ''));
    $this->assertFalse(NestedAttribute::exists($resource, 'a.b.c'), 'Walks through a scalar.');
  }

  /**
   * The status report line of the refused logins (Redmine #73149).
   *
   * Read through the requirements of the system manager, as
   * /admin/reports/status and drush rq read it: hook_requirements() before
   * Drupal 11.3, hook_runtime_requirements() from 11.3.
   */
  public function testStatusReportLine(): void {
    // The system module reads the info of the install profile, which a kernel
    // test does not install.
    $this->setInstallProfile('');
    $line = $this->container->get('system.manager')->listRequirements()['vactory_sso_unverified_email'];
    $this->assertSame([
      'title' => 'SSO: unverified emails',
      'value' => 'No SSO login refused',
      'description' => '',
      'severity' => REQUIREMENT_OK,
    ], $this->normalize($line));

    $this->container->get('keyvalue')->get(UnverifiedEmailTracker::COLLECTION)
      ->set('jane@example.com', ['count' => 1]);
    $line = $this->container->get('system.manager')->listRequirements()['vactory_sso_unverified_email'];
    $this->assertSame([
      'title' => 'SSO: unverified emails',
      'value' => '1 address refused',
      'description' => 'The identity provider did not report email_verified = true for these addresses, and the SSO login was refused. List them with <code>drush vactory-sso:unverified-emails</code>, then verify the emails on the identity provider.',
      'severity' => REQUIREMENT_WARNING,
    ], $this->normalize($line));
  }

  /**
   * A line of the status report, as strings and an integer severity.
   *
   * The severity is an enum from Drupal 11.2 (hook_runtime_requirements()),
   * an integer before.
   */
  private function normalize(array $line): array {
    $severity = $line['severity'];
    return [
      'title' => (string) $line['title'],
      'value' => (string) $line['value'],
      'description' => (string) $line['description'],
      'severity' => $severity instanceof \BackedEnum ? $severity->value : $severity,
    ];
  }

}
