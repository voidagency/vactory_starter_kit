<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\MemoryBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\vactory_decoupled\SimpleOauthAuthenticationProvider;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Psr\Log\AbstractLogger;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

/**
 * Google and Facebook paths of the Simple OAuth provider (Redmine #71366).
 *
 * An existing account is linked only by a verified email, never by its
 * name; the super admin, blocked accounts and admin roles are refused; the
 * audience is checked when it is configured, and a token accepted without
 * that check is logged and reported on the status report (Redmine #71742).
 * The providers are a mocked HTTP client.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled\SimpleOauthAuthenticationProvider
 * @group vactory_decoupled
 */
class SimpleOauthSocialTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Queued provider responses.
   *
   * @var \GuzzleHttp\Handler\MockHandler
   */
  protected $mockHandler;

  /**
   * HTTP requests sent (Guzzle history).
   *
   * @var array
   */
  protected $history = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->register('cache.vactory_decoupled_oauth', MemoryBackend::class)
      ->addArgument(new Reference('datetime.time'));
    $container->register('vactory_decoupled.user_manager', \stdClass::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $module_list = $this->container->get('extension.list.module');
    foreach (['simple_oauth', 'vactory_decoupled'] as $module) {
      $path = $this->root . '/' . $module_list->getPath($module) . '/src';
      $this->classLoader->addPsr4('Drupal\\' . $module . '\\', $path);
    }
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    // The super admin, uid 1.
    $this->createAccount('admin', 'admin@example.test');

    $this->mockHandler = new MockHandler();
    $stack = HandlerStack::create($this->mockHandler);
    $stack->push(Middleware::history($this->history));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * Creates an account.
   */
  protected function createAccount(string $name, string $mail, int $status = 1, array $roles = []) {
    $user = User::create([
      'name' => $name,
      'mail' => $mail,
      'status' => $status,
      'roles' => $roles,
    ]);
    $user->save();
    return $user;
  }

  /**
   * Queues JSON responses of the provider.
   */
  protected function queue(array ...$bodies): void {
    foreach ($bodies as $body) {
      $headers = ['Content-Type' => 'application/json'];
      $this->mockHandler->append(new Response(200, $headers, json_encode($body)));
    }
  }

  /**
   * Authenticates a bearer token for a provider.
   */
  protected function authenticate(string $provider, string $token) {
    $request = Request::create('/api/test');
    $request->headers->set('X-Auth-Provider', $provider);
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $class = new \ReflectionClass(SimpleOauthAuthenticationProvider::class);
    $instance = $class->newInstanceWithoutConstructor();
    return $instance->authenticate($request);
  }

  /**
   * Asserts a refused token.
   */
  protected function assertRefused(string $provider, string $token, string $message): void {
    try {
      $this->authenticate($provider, $token);
      $this->fail('UnauthorizedHttpException expected.');
    }
    catch (UnauthorizedHttpException $e) {
      $this->assertSame($message, $e->getMessage());
      $this->assertSame(401, $e->getStatusCode());
      $realm = 'Bearer realm="' . $provider . '"';
      $this->assertSame(['WWW-Authenticate' => $realm], $e->getHeaders());
    }
  }

  /**
   * Google userinfo payload.
   */
  protected function google(string $sub, string $email, $verified = TRUE, array $extra = []): array {
    return ['sub' => $sub, 'email' => $email, 'email_verified' => $verified] + $extra;
  }

  /**
   * Facebook /me payload.
   */
  protected function facebook(string $id, string $email): array {
    return ['id' => $id, 'name' => 'A B', 'email' => $email];
  }

  /**
   * Facebook debug_token payload.
   */
  protected function debugToken(bool $valid, string $app_id): array {
    return ['data' => ['is_valid' => $valid, 'app_id' => $app_id]];
  }

  /**
   * Number of accounts.
   */
  protected function userCount(): int {
    return (int) \Drupal::entityQuery('user')
      ->accessCheck(FALSE)
      ->condition('uid', 0, '>')
      ->count()
      ->execute();
  }

  /**
   * A verified Google email links the existing account.
   */
  public function testGoogleLinksByVerifiedEmail(): void {
    $bob = $this->createAccount('bob', 'bob@example.test');
    $this->queue($this->google('g1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-1')->id());
    $this->assertCount(1, $this->history, 'No tokeninfo call without GOOGLE_CLIENT_ID.');

    // Same token: served from the cache.
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-1')->id());
    $this->assertCount(1, $this->history);
  }

  /**
   * An unverified Google email never links an existing account.
   */
  public function testGoogleUnverifiedEmailNotLinked(): void {
    $bob = $this->createAccount('bob', 'bob@example.test');
    foreach ([FALSE, 'false', NULL] as $i => $verified) {
      $this->queue($this->google('g2', 'bob@example.test', $verified));
      $user = $this->authenticate('google', 'tok-unverified-' . $i);
      $this->assertNotEquals($bob->id(), $user->id());
      $this->assertSame('g2@google.com', $user->getAccountName());
      $this->assertSame('g2@google.com', $user->getEmail());
    }
    // One account for this identity, reused.
    $this->assertSame(3, $this->userCount());
  }

  /**
   * An account is never linked by its name.
   */
  public function testNoLinkByName(): void {
    // An account whose name is the email of someone else.
    $eve = $this->createAccount('carol@example.test', 'eve@example.test');
    $this->queue($this->google('g3', 'carol@example.test'));
    $user = $this->authenticate('google', 'tok-3');
    $this->assertNotEquals($eve->id(), $user->id());
    // The name is taken: the new account uses the provider identity.
    $this->assertSame('g3@google.com', $user->getAccountName());
    $this->assertSame('carol@example.test', $user->getEmail());
  }

  /**
   * New accounts are created with the verified email as name.
   */
  public function testAccountCreation(): void {
    $this->queue($this->google('g4', 'dan@example.test', TRUE, ['given_name' => 'Dan']));
    $user = $this->authenticate('google', 'tok-4');
    $this->assertSame('dan@example.test', $user->getAccountName());
    $this->assertTrue($user->isActive());
    $this->assertSame([], $user->getRoles(TRUE));
  }

  /**
   * An account someone registered under the provider name is not taken over.
   *
   * Accounts created for an identity without a verified email are found by
   * the identity stored in users_data, never by their name.
   */
  public function testProviderNameNotTakenOver(): void {
    // Registered by someone else, with a password, under the provider name.
    $squatter = User::create([
      'name' => 'g5@google.com',
      'mail' => 'g5@google.com',
      'pass' => 'a-password',
      'status' => 1,
    ]);
    $squatter->save();
    $this->queue($this->google('g5', 'victim@example.test', FALSE));
    $user = $this->authenticate('google', 'tok-5');
    $this->assertNotEquals($squatter->id(), $user->id());
    $this->assertStringStartsWith('google-', $user->getAccountName());

    // The same identity finds its own account again, by its mark.
    $this->queue($this->google('g5', 'victim@example.test', FALSE));
    $this->assertSame($user->id(), $this->authenticate('google', 'tok-5b')->id());
  }

  /**
   * An account created before the mark (no password) is taken over once.
   */
  public function testLegacyProviderAccount(): void {
    $legacy = $this->createAccount('f6@facebook.com', 'f6@facebook.com');
    $this->queue(['id' => 'f6', 'name' => 'A B']);
    $this->assertSame($legacy->id(), $this->authenticate('facebook', 'tok-6')->id());
    $mark = \Drupal::service('user.data')->get('vactory_decoupled', $legacy->id(), 'social_identity');
    $this->assertSame('facebook:f6', $mark);
  }

  /**
   * The super admin, blocked accounts and admin roles are refused.
   */
  public function testRefusedAccounts(): void {
    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
    ])->save();
    $this->createAccount('blocked', 'blocked@example.test', 0);
    $this->createAccount('boss', 'boss@example.test', 1, ['administrator']);
    $before = $this->userCount();

    foreach (['admin', 'blocked', 'boss'] as $i => $name) {
      $this->queue($this->google('g-' . $name, $name . '@example.test'));
      $this->assertRefused('google', 'tok-google-' . $i, 'Access denied');
      $this->queue($this->facebook('f-' . $name, $name . '@example.test'));
      $this->assertRefused('facebook', 'tok-facebook-' . $i, 'Access denied');
    }
    $this->assertSame($before, $this->userCount());
  }

  /**
   * The cache holds the provider answer, never the token nor the account.
   *
   * Blocking an account or giving it an admin role applies at once, even
   * for a cached token.
   */
  public function testCacheAndAccountChanges(): void {
    $bob = $this->createAccount('bob', 'bob@example.test');
    $this->queue($this->google('g1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-cached')->id());

    $cache = \Drupal::cache('vactory_decoupled_oauth');
    $this->assertFalse($cache->get('google:tok-cached'), 'The token is not a cache id.');
    $this->assertNotFalse($cache->get('google:' . hash('sha256', 'tok-cached')));

    $bob->block()->save();
    $this->assertRefused('google', 'tok-cached', 'Access denied');
    Role::create([
      'id' => 'administrator',
      'label' => 'Administrator',
      'is_admin' => TRUE,
    ])->save();
    $bob->activate()->addRole('administrator');
    $bob->save();
    $this->assertRefused('google', 'tok-cached', 'Access denied');
    $this->assertCount(1, $this->history, 'Served from the cache.');
  }

  /**
   * GOOGLE_CLIENT_ID: the token must be issued for this client.
   */
  public function testGoogleAudience(): void {
    $this->setSetting('GOOGLE_CLIENT_ID', ['client-a', 'client-b']);
    $bob = $this->createAccount('bob', 'bob@example.test');

    $this->queue(['aud' => 'other-app', 'azp' => 'other-app']);
    $this->assertRefused('google', 'tok-other', 'Access token could not be verified');
    $this->assertCount(1, $this->history, 'No userinfo call: other client.');
    $uri = (string) $this->history[0]['request']->getUri();
    $this->assertStringStartsWith('https://oauth2.googleapis.com/tokeninfo', $uri);

    $this->queue(['aud' => 'client-b'], $this->google('g1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-ok')->id());
  }

  /**
   * FACEBOOK_APP_ID and FACEBOOK_APP_SECRET: the token must be for this app.
   */
  public function testFacebookApplication(): void {
    $this->setSetting('FACEBOOK_APP_ID', '1234');
    $this->setSetting('FACEBOOK_APP_SECRET', 'app-secret');
    $bob = $this->createAccount('bob', 'bob@example.test');

    $this->queue($this->debugToken(TRUE, '9999'));
    $this->assertRefused('facebook', 'tok-other', 'Access token could not be verified');
    $this->queue($this->debugToken(FALSE, '1234'));
    $this->assertRefused('facebook', 'tok-invalid', 'Access token could not be verified');

    $this->queue($this->debugToken(TRUE, '1234'), $this->facebook('f1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('facebook', 'tok-ok')->id());
    $this->assertStringContainsString('debug_token', (string) $this->history[2]['request']->getUri());
  }

  /**
   * Without the audience settings, a token is accepted and signalled.
   *
   * Redmine #71742: deprecated in 3.4.2 (warning in the vactory_decoupled log,
   * at most once an hour per provider, and on the status report), required
   * in 3.5.0. Before 3.4.2, such a token was accepted silently.
   */
  public function testAudienceNotCheckedSignalled(): void {
    $logs = $this->captureLogs();
    $this->assertSame([], $this->audienceRequirements(), 'Nothing reported before a token.');

    // Google, without GOOGLE_CLIENT_ID: still accepted, no tokeninfo call.
    $bob = $this->createAccount('bob', 'bob@example.test');
    $this->queue($this->google('g1', 'bob@example.test'), $this->google('g1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-1')->id());
    $this->assertSame($bob->id(), $this->authenticate('google', 'tok-2')->id());
    $this->assertCount(2, $this->history);
    $this->assertCount(1, $logs->records, 'Logged once an hour.');
    $this->assertSame(RfcLogLevel::WARNING, $logs->records[0][0]);
    $this->assertStringContainsString('GOOGLE_CLIENT_ID', $logs->records[0][1]);
    $this->assertStringContainsString('3.5.0', $logs->records[0][1]);
    $this->assertSame(['vactory_decoupled_google_audience'], array_keys($this->audienceRequirements()));
    $requirement = $this->audienceRequirements()['vactory_decoupled_google_audience'];
    $this->assertSame(REQUIREMENT_WARNING, $requirement['severity']);
    $this->assertStringContainsString('GOOGLE_CLIENT_ID', (string) $requirement['description']);

    // A token the provider refuses is not signalled.
    $this->mockHandler->append(new Response(401, [], '{"error":"invalid_token"}'));
    $this->assertRefused('facebook', 'tok-bad', 'Access token could not be verified');
    $this->assertArrayNotHasKey('vactory_decoupled_facebook_audience', $this->audienceRequirements());

    // Facebook, without FACEBOOK_APP_ID and FACEBOOK_APP_SECRET.
    $this->queue($this->facebook('f1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('facebook', 'tok-3')->id());
    $this->assertCount(2, $logs->records);
    $this->assertStringContainsString('FACEBOOK_APP_SECRET', $logs->records[1][1]);
    $this->assertArrayHasKey('vactory_decoupled_facebook_audience', $this->audienceRequirements());

    // Configured: nothing reported, nothing logged.
    $this->setSetting('GOOGLE_CLIENT_ID', 'client-a');
    $this->setSetting('FACEBOOK_APP_ID', '1234');
    $this->setSetting('FACEBOOK_APP_SECRET', 'app-secret');
    $this->assertSame([], $this->audienceRequirements());
    $this->queue(['aud' => 'client-a'], $this->google('g1', 'bob@example.test'));
    $this->queue($this->debugToken(TRUE, '1234'), $this->facebook('f1', 'bob@example.test'));
    $this->authenticate('google', 'tok-4');
    $this->authenticate('facebook', 'tok-5');
    $this->assertCount(2, $logs->records);
    $this->assertSame([], $this->audienceRequirements('install'));
  }

  /**
   * Only one of the two Facebook settings: reported, even before a token.
   *
   * The application is not checked without both (Redmine #71742).
   */
  public function testFacebookIncompleteSettings(): void {
    $logs = $this->captureLogs();
    $this->setSetting('FACEBOOK_APP_ID', '1234');
    $this->assertArrayHasKey('vactory_decoupled_facebook_audience', $this->audienceRequirements());

    $bob = $this->createAccount('bob', 'bob@example.test');
    $this->queue($this->facebook('f1', 'bob@example.test'));
    $this->assertSame($bob->id(), $this->authenticate('facebook', 'tok-1')->id());
    $this->assertCount(1, $this->history, 'No debug_token call without the secret.');
    $this->assertCount(1, $logs->records);
  }

  /**
   * Status report entries of the audience settings.
   */
  protected function audienceRequirements(string $phase = 'runtime'): array {
    $path = $this->container->get('extension.list.module')->getPath('vactory_decoupled');
    require_once $this->root . '/' . $path . '/vactory_decoupled.install';
    return array_intersect_key(vactory_decoupled_requirements($phase), array_flip([
      'vactory_decoupled_google_audience',
      'vactory_decoupled_facebook_audience',
    ]));
  }

  /**
   * Captures the messages of the vactory_decoupled log channel.
   */
  protected function captureLogs(): object {
    $logger = new class() extends AbstractLogger {

      /**
       * Level and message of each record.
       *
       * @var array
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, $message, array $context = []): void {
        if (($context['channel'] ?? '') === 'vactory_decoupled') {
          $placeholders = array_filter($context, fn ($key) => str_starts_with((string) $key, '@'), ARRAY_FILTER_USE_KEY);
          $this->records[] = [$level, strtr((string) $message, $placeholders)];
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    return $logger;
  }

  /**
   * A token the provider rejects gives a 401, not a server error.
   */
  public function testProviderError(): void {
    $this->mockHandler->append(new Response(401, [], '{"error":"invalid_token"}'));
    $this->assertRefused('google', 'tok-bad', 'Access token could not be verified');
    $this->queue(['id' => '']);
    $this->assertRefused('facebook', 'tok-empty', 'Access token could not be verified');
    $this->assertSame(1, $this->userCount());
  }

}
