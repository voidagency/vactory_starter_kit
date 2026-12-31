<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\Tests\simple_oauth_password_grant\Kernel\AuthorizedRequestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;

/**
 * The password grant follows the rules of the login by the API.
 *
 * Redmine #73600. An account with a role excluded from the login by the API
 * (vactory_decoupled.settings:auth_roles_excluded), or one that tfa asks for
 * a second factor, gets no token with its password alone, on /oauth/token as
 * on the login route of the front. Other accounts and other grants do not
 * change.
 *
 * Requests go through the HTTP kernel and the real routes. vactory_decoupled
 * has too many dependencies to be installed in a Kernel test: its services
 * for the password grant and its login route are registered from its own
 * services.yml and routing.yml, as in OneTimeTokenFloodTest.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class PasswordGrantLoginRulesTest extends AuthorizedRequestBase implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'consumers',
    'file',
    'image',
    'options',
    'serialization',
    'system',
    'simple_oauth',
    'simple_oauth_test',
    'user',
    'simple_oauth_password_grant',
    'key',
    'encrypt',
    'tfa',
  ];

  /**
   * {@inheritdoc}
   *
   * The schema of vactory_decoupled.settings comes with the module, which is
   * not installed here.
   */
  protected static $configSchemaCheckerExclusions = ['vactory_decoupled.settings'];

  /**
   * Services of vactory_decoupled registered in the test.
   */
  private const SERVICES = [
    'vactory_decoupled.password_login_policy',
    'vactory_decoupled.password_grant_user_repository',
  ];

  /**
   * Role required by tfa.
   */
  private const TFA_ROLE = 'tfa_required_73600';

  /**
   * Role excluded from the login by the API.
   */
  private const EXCLUDED_ROLE = 'api_excluded_73600';

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'))['services'];
    foreach (self::SERVICES as $id) {
      if (!isset($services[$id])) {
        continue;
      }
      $definition = $services[$id];
      $arguments = array_map(static fn(string $argument) => new Reference(ltrim($argument, '@')), $definition['arguments']);
      $service = $container->register($id, $definition['class'])->setArguments($arguments);
      if (isset($definition['decorates'])) {
        $service->setDecoratedService($definition['decorates']);
      }
    }
    // Adds the login route of vactory_decoupled (see onRoutes()).
    $container->register('vactory_decoupled_test.routes', static::class)
      ->setSynthetic(TRUE)
      ->addTag('event_subscriber');
    $container->set('vactory_decoupled_test.routes', $this);
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [RoutingEvents::DYNAMIC => 'onRoutes'];
  }

  /**
   * Adds the login route of vactory_decoupled, from its routing.yml.
   */
  public function onRoutes(RouteBuildEvent $event): void {
    $routes = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.routing.yml'));
    $route = $routes['vactory_decoupled.login_token'];
    $event->getRouteCollection()->add('vactory_decoupled.login_token', new Route($route['path'], $route['defaults'], $route['requirements'], [], '', [], $route['methods']));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $loader = $this->container->get('class_loader');
    $loader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['tfa']);
    // High limits: the flood control is not measured here.
    $this->config('user.flood')->set('ip_limit', 1000)->set('user_limit', 1000)->save();
    foreach ([self::TFA_ROLE, self::EXCLUDED_ROLE] as $rid) {
      Role::create(['id' => $rid, 'label' => $rid])->save();
    }
    $this->config('vactory_decoupled.settings')->set('auth_roles_excluded', [self::EXCLUDED_ROLE])->save();
    $this->config('tfa.settings')
      ->set('enabled', TRUE)
      ->set('default_validation_plugin', 'tfa_totp')
      ->set('required_roles', [self::TFA_ROLE => self::TFA_ROLE])
      ->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * An account with a role excluded from the API login gets no token.
   */
  public function testExcludedRoleRefused(): void {
    $account = $this->account([self::EXCLUDED_ROLE]);
    $this->assertRefusedLikeWrongPassword($account);
  }

  /**
   * An account with a role required by tfa gets no token.
   */
  public function testTfaRequiredRoleRefused(): void {
    $account = $this->account([self::TFA_ROLE]);
    $this->assertRefusedLikeWrongPassword($account);
  }

  /**
   * An account that set up its second factor gets no token, any role.
   */
  public function testTfaSetUpAccountRefused(): void {
    $account = $this->account();
    $this->setUpSecondFactor($account);
    $this->assertRefusedLikeWrongPassword($account);
  }

  /**
   * An account for which tfa is not required gets its token.
   */
  public function testTfaNotRequiredAccepted(): void {
    $role = 'not_required_73600';
    Role::create(['id' => $role, 'label' => $role])->save();
    $this->assertValidTokenResponse($this->requestToken($this->account([$role])), TRUE);
  }

  /**
   * An ordinary account gets its token, and refreshes it.
   */
  public function testOrdinaryAccountAccepted(): void {
    $token = $this->assertValidTokenResponse($this->requestToken($this->account()), TRUE);
    $this->assertValidTokenResponse($this->refresh($token['refresh_token']), TRUE);
  }

  /**
   * Tfa off, or without a validation plugin: behaviour before the fix.
   */
  public function testTfaOffKeepsBehaviour(): void {
    $account = $this->account([self::TFA_ROLE]);
    $this->config('tfa.settings')->set('enabled', FALSE)->save();
    $this->assertValidTokenResponse($this->requestToken($account), TRUE);
    $this->config('tfa.settings')->set('enabled', TRUE)->set('default_validation_plugin', '')->save();
    $this->assertValidTokenResponse($this->requestToken($account), TRUE);
  }

  /**
   * The login route of the front refuses an account required by tfa too.
   *
   * An excluded role keeps the answer of that route (403, Redmine #71357).
   */
  public function testLoginRoute(): void {
    $tfa = $this->account([self::TFA_ROLE]);
    $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($this->requestToken($tfa, NULL, '/oauth/login-token')));
    $excluded = $this->account([self::EXCLUDED_ROLE]);
    $this->assertSame([Response::HTTP_FORBIDDEN, 'auth_access_limit'], $this->summary($this->requestToken($excluded, NULL, '/oauth/login-token')));
    $this->assertValidTokenResponse($this->requestToken($this->account(), NULL, '/oauth/login-token'), TRUE);
  }

  /**
   * A refused account with its right password is blocked as with wrong ones.
   *
   * Each refusal counts in the flood control of the password grant and never
   * clears it: the count does not tell which password was right.
   */
  public function testRefusedRightPasswordCountsAsFailure(): void {
    $this->config('user.flood')->set('user_limit', 5)->save();
    $wrong = $this->account();
    $tfa = $this->account([self::TFA_ROLE]);
    $excluded = $this->account([self::EXCLUDED_ROLE]);
    $blocked = $this->failFiveTimes($wrong, 'wrong-password');
    $this->assertSame([Response::HTTP_FORBIDDEN, 'flood_user_blocked'], $blocked);
    $this->assertSame($blocked, $this->failFiveTimes($tfa, NULL), 'Account required by tfa, right password.');
    $this->assertSame($blocked, $this->failFiveTimes($excluded, NULL), 'Excluded role, right password.');
    // Alternating right and wrong passwords does not reset the count either.
    $alternating = $this->account([self::TFA_ROLE]);
    foreach (['wrong-password', NULL, 'wrong-password', NULL, NULL] as $password) {
      $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($this->requestToken($alternating, $password)));
    }
    $this->assertSame($blocked, $this->summary($this->requestToken($alternating)));
  }

  /**
   * Five refused attempts, then the answer to a sixth with the right password.
   */
  private function failFiveTimes(UserInterface $account, ?string $password): array {
    for ($i = 0; $i < 5; $i++) {
      $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($this->requestToken($account, $password)));
    }
    return $this->summary($this->requestToken($account));
  }

  /**
   * Update: tokens of the refused accounts are revoked, refresh included.
   */
  public function testPostUpdateRevokesRefusedTokens(): void {
    $tfa = $this->account();
    $tfa_token = $this->assertValidTokenResponse($this->requestToken($tfa), TRUE);
    $ordinary_token = $this->assertValidTokenResponse($this->requestToken($this->account()), TRUE);
    // The account sets up its second factor after its token was issued.
    $this->setUpSecondFactor($tfa);

    require_once dirname(__DIR__, 3) . '/vactory_decoupled.post_update.php';
    vactory_decoupled_post_update_revoke_password_refused_tokens();

    $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($this->refresh($tfa_token['refresh_token'])));
    $this->assertValidTokenResponse($this->refresh($ordinary_token['refresh_token']), TRUE);
  }

  /**
   * Asserts the account is refused as with a wrong password.
   */
  private function assertRefusedLikeWrongPassword(UserInterface $account): void {
    $refused = $this->requestToken($account);
    $wrong = $this->requestToken($account, 'wrong-password');
    $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($refused));
    $this->assertSame((string) $wrong->getContent(), (string) $refused->getContent());
    $this->assertArrayNotHasKey('access_token', json_decode((string) $refused->getContent(), TRUE));
  }

  /**
   * Stores a second factor set up by the account, as tfa does.
   */
  private function setUpSecondFactor(UserInterface $account): void {
    $this->container->get('user.data')->set('tfa', (int) $account->id(), 'tfa_user_settings', [
      'status' => 1,
      'saved' => 0,
      'data' => ['plugins' => ['tfa_totp' => 'tfa_totp']],
      'validation_skipped' => 0,
    ]);
  }

  /**
   * Creates an account with the test password and these roles.
   */
  private function account(array $roles = []): UserInterface {
    $account = $this->drupalCreateUser();
    foreach ($roles as $rid) {
      $account->addRole($rid);
    }
    $account->setPassword($this->password)->save();
    return $account;
  }

  /**
   * Requests a token with the password grant.
   */
  private function requestToken(UserInterface $account, ?string $password = NULL, ?string $path = NULL): Response {
    $request = Request::create($path ?? $this->url->toString(), 'POST', [
      'grant_type' => 'password',
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'username' => $account->getAccountName(),
      'password' => $password ?? $this->password,
    ]);
    return $this->httpKernel->handle($request);
  }

  /**
   * Refreshes a token.
   */
  private function refresh(string $refresh_token): Response {
    return $this->httpKernel->handle(Request::create($this->url->toString(), 'POST', [
      'grant_type' => 'refresh_token',
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'refresh_token' => $refresh_token,
    ]));
  }

  /**
   * Status code and OAuth error code of a response.
   */
  private function summary(Response $response): array {
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)['error'] ?? NULL];
  }

}
