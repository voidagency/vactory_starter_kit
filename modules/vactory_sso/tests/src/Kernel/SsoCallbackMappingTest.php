<?php

namespace Drupal\Tests\vactory_sso\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\oauth_login_oauth2\Controller\miniorange_oauth_clientController;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Routing\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the attribute mapping through the whole SSO callback.
 *
 * The callback controller of oauth_login_oauth2 runs as in production: it
 * fetches the access token and the userinfo response from a mocked identity
 * provider, then logs the user in, which runs vactory_sso_user_login().
 *
 * @group vactory_sso
 */
#[RunTestsInSeparateProcesses]
class SsoCallbackMappingTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * Token endpoint of the mocked identity provider.
   */
  private const TOKEN = 'https://idp.example.com/realms/test/protocol/openid-connect/token';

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
    'dblog',
    'oauth_login_oauth2',
    'vactory_sso',
  ];

  /**
   * The session of the callback request.
   */
  private Session $session;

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
    $this->installSchema('dblog', ['watchdog']);
    $this->config('vactory_sso.settings')
      ->set('max_attr_count', 2)
      ->set('vactory_sso_drupal_user_attr_1', 'timezone')
      ->set('vactory_sso_keycloak_user_attr_1', 'attributes.timezone')
      ->set('vactory_sso_drupal_user_attr_2', 'init')
      ->set('vactory_sso_keycloak_user_attr_2', 'email')
      ->save();
    $this->config('oauth_login_oauth2.settings')
      ->set('miniorange_auth_client_callback_uri', 'https://site.example.com/mo_callback')
      ->set('miniorange_auth_client_client_secret', '')
      ->set('miniorange_auth_client_client_id', 'drupal')
      ->set('miniorange_auth_client_access_token_ep', self::TOKEN)
      ->set('miniorange_auth_client_user_info_ep', self::USERINFO)
      ->set('miniorange_oauth_client_email_attr_val', 'email')
      ->save();
    // The session used by the controller and by user_login_finalize().
    $this->session = new Session(new MockArraySessionStorage());
    $this->container->set('session', $this->session);
  }

  /**
   * Claims of the test user, as returned by Keycloak.
   */
  private function claims(): array {
    return [
      'sub' => 'f3c1',
      'email' => 'jane@example.com',
      'email_verified' => TRUE,
      'given_name' => 'Jane',
      'attributes' => ['timezone' => ['Africa/Casablanca']],
    ];
  }

  /**
   * Creates the Drupal account the identity provider logs in.
   */
  private function createSsoUser(): UserInterface {
    $account = $this->createUser([], 'jane', FALSE, ['mail' => 'jane@example.com']);
    $account->set('timezone', 'Europe/Paris')->set('init', 'before@example.com')->save();
    return $account;
  }

  /**
   * Runs the SSO callback for an identity provider returning these claims.
   */
  private function ssoCallback(array $claims): RedirectResponse {
    $this->container->get('http_handler_stack')->setHandler(new MockHandler([
      new Response(200, ['Content-Type' => 'application/json'], json_encode(['access_token' => 'access-token'])),
      new Response(200, ['Content-Type' => 'application/json'], json_encode($claims)),
    ]));
    $state = base64_encode(json_encode(['destination' => '/']));
    $this->session->set('oauth2state', $state);
    $request = Request::create('/mo_callback', 'GET', ['code' => 'authorization-code', 'state' => $state]);
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'oauth_login_oauth2.mo_login');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, new Route('/mo_callback'));
    $request->setSession($this->session);
    $this->container->get('request_stack')->push($request);
    return $this->container->get('class_resolver')
      ->getInstanceFromDefinition(miniorange_oauth_clientController::class)
      ->miniorange_oauth_client_mo_login();
  }

  /**
   * Messages logged on the vactory_sso channel.
   */
  private function loggedMessages(): array {
    $messages = [];
    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'vactory_sso')
      ->execute();
    foreach ($rows as $row) {
      $messages[] = strtr($row->message, unserialize($row->variables, ['allowed_classes' => FALSE]) ?: []);
    }
    return $messages;
  }

  /**
   * Mapped attributes are copied to the user at login.
   */
  public function testMappedAttributesCopied(): void {
    $account = $this->createSsoUser();

    $response = $this->ssoCallback($this->claims());

    $this->assertSame('/', $response->getTargetUrl());
    $this->assertSame((int) $account->id(), (int) $this->session->get('uid'));
    $user = User::load($account->id());
    $this->assertSame('Africa/Casablanca', $user->getTimeZone());
    $this->assertSame('jane@example.com', $user->getInitialEmail());
  }

  /**
   * An attribute absent from the userinfo response leaves the field as is.
   *
   * Before #71226 the field was emptied at each login.
   */
  public function testAbsentAttribute(): void {
    $account = $this->createSsoUser();
    $claims = $this->claims();
    unset($claims['attributes']);

    $this->ssoCallback($claims);

    $user = User::load($account->id());
    $this->assertSame('Europe/Paris', $user->getTimeZone());
    $this->assertSame('jane@example.com', $user->getInitialEmail());
  }

  /**
   * An attribute sent empty still empties the field.
   */
  public function testEmptyAttribute(): void {
    $account = $this->createSsoUser();
    $claims = $this->claims();
    $claims['attributes']['timezone'] = [];

    $this->ssoCallback($claims);

    $this->assertNull(User::load($account->id())->getTimeZone());
  }

  /**
   * A mapping to a field the user entity does not have is skipped and logged.
   *
   * Before #71226 the whole login failed.
   */
  public function testInvalidFieldName(): void {
    $this->config('vactory_sso.settings')
      ->set('max_attr_count', 3)
      ->set('vactory_sso_drupal_user_attr_3', 'field_does_not_exist')
      ->set('vactory_sso_keycloak_user_attr_3', 'given_name')
      ->save();
    $account = $this->createSsoUser();

    $response = $this->ssoCallback($this->claims());

    $this->assertSame('/', $response->getTargetUrl());
    $this->assertSame((int) $account->id(), (int) $this->session->get('uid'));
    // The other mapped fields are still copied.
    $user = User::load($account->id());
    $this->assertSame('Africa/Casablanca', $user->getTimeZone());
    $this->assertSame('jane@example.com', $user->getInitialEmail());
    $this->assertSame([
      'SSO attribute mapping 3 ignored: the user entity has no field field_does_not_exist.',
    ], $this->loggedMessages());
  }

  /**
   * A mapping to a protected user field is skipped and logged.
   *
   * Fields that identify the account or decide its access (roles, status,
   * name, password…) are never written from the identity provider, even by
   * a mapping saved before 3.4.2 (Redmine #73038).
   */
  public function testProtectedFieldsNotWritten(): void {
    Role::create(['id' => 'administrator', 'label' => 'Administrator'])->save();
    $this->config('vactory_sso.settings')
      ->set('max_attr_count', 5)
      ->set('vactory_sso_drupal_user_attr_1', 'roles')
      ->set('vactory_sso_keycloak_user_attr_1', 'groups')
      ->set('vactory_sso_drupal_user_attr_2', 'status')
      ->set('vactory_sso_keycloak_user_attr_2', 'enabled')
      ->set('vactory_sso_drupal_user_attr_3', 'name')
      ->set('vactory_sso_keycloak_user_attr_3', 'preferred_username')
      ->set('vactory_sso_drupal_user_attr_4', 'pass')
      ->set('vactory_sso_keycloak_user_attr_4', 'given_name')
      ->set('vactory_sso_drupal_user_attr_5', 'mail')
      ->set('vactory_sso_keycloak_user_attr_5', 'attributes.email')
      ->save();
    $account = $this->createSsoUser();
    $pass = $account->getPassword();
    $claims = $this->claims() + [
      'groups' => ['administrator'],
      'enabled' => 0,
      'preferred_username' => 'someone-else',
    ];
    $claims['attributes']['email'] = ['jane.doe@example.com'];

    $response = $this->ssoCallback($claims);

    $this->assertSame('/', $response->getTargetUrl());
    $this->assertSame((int) $account->id(), (int) $this->session->get('uid'));
    $user = User::load($account->id());
    $this->assertSame([], $user->getRoles(TRUE));
    $this->assertTrue($user->isActive());
    $this->assertSame('jane', $user->getAccountName());
    $this->assertSame($pass, $user->getPassword());
    // The e-mail address is still copied.
    $this->assertSame('jane.doe@example.com', $user->getEmail());
    $this->assertSame([
      'SSO attribute mapping 1 ignored: the user field roles cannot be filled from the identity provider.',
      'SSO attribute mapping 2 ignored: the user field status cannot be filled from the identity provider.',
      'SSO attribute mapping 3 ignored: the user field name cannot be filled from the identity provider.',
      'SSO attribute mapping 4 ignored: the user field pass cannot be filled from the identity provider.',
    ], $this->loggedMessages());
  }

  /**
   * The claims of the identity provider are not kept in the session.
   */
  public function testClaimsNotKeptInSession(): void {
    $account = $this->createSsoUser();

    $this->ssoCallback($this->claims());

    $this->assertSame((int) $account->id(), (int) $this->session->get('uid'));
    $stored = serialize($this->session->all());
    foreach (['f3c1', 'Jane', 'Africa/Casablanca', 'jane@example.com'] as $claim) {
      $this->assertStringNotContainsString($claim, $stored);
    }
    $this->assertNull($this->container->get('vactory_sso.userinfo_collector')->get());
  }

}
