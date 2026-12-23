<?php

namespace Drupal\Tests\vactory_decoupled_espace_prive\Kernel;

use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use Drupal\consumers\Entity\Consumer;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the login controller (/oauth/login-token).
 *
 * Kernel test since Redmine #73179: as a test of the existing site, it
 * installed vactory_decoupled, simple_oauth, consumers and flood_control on
 * the site shared by the other tests. The modules are installed here as
 * "drush en" does, and each request goes through the HTTP kernel of the test
 * site (route, controller, simple_oauth), in this process. Same assertions.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class LoginControllerTest extends ModuleInstallTestBase {

  use UserCreationTrait;

  const USER_PASSWORD = 'User@VOID123';

  /**
   * Test user (authenticated).
   *
   * @var \Drupal\user\Entity\User
   */
  protected User $user;

  /**
   * OAuth client credentials.
   *
   * @var string
   */
  protected string $clientId;

  /**
   * OAuth client secret.
   *
   * @var string
   */
  protected string $clientSecret;

  /**
   * Directory of the signing keys generated for the test.
   */
  protected string $keysDir;

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // vactory_user: the fields of the accounts (field_first_name…), read by
    // vactory_decoupled when it answers, as on the sites of the profile.
    $this->container->get('module_installer')->install([
      'vactory_user',
      'vactory_decoupled',
      'simple_oauth',
      'consumers',
      'flood_control',
    ]);
    $this->container->get('router.builder')->rebuild();

    $this->user = $this->createUser([], NULL, FALSE, ['pass' => self::USER_PASSWORD]);

    // Signing keys of simple_oauth.
    $this->keysDir = $this->siteDirectory . '/oauth-keys';
    mkdir($this->keysDir, 0700, TRUE);
    $key = openssl_pkey_new([
      'private_key_bits' => 2048,
      'private_key_type' => OPENSSL_KEYTYPE_RSA,
    ]);
    openssl_pkey_export($key, $private_key);
    file_put_contents($this->keysDir . '/private_test.key', $private_key);
    file_put_contents($this->keysDir . '/public_test.key', openssl_pkey_get_details($key)['key']);
    chmod($this->keysDir . '/private_test.key', 0600);
    chmod($this->keysDir . '/public_test.key', 0644);
    $this->config('simple_oauth.settings')
      ->set('public_key', $this->keysDir . '/public_test.key')
      ->set('private_key', $this->keysDir . '/private_test.key')
      ->save();

    // Disable reCAPTCHA protection for tests by clearing protected routes.
    $this->config('vactory_decoupled.settings')->set('routes', '')->save();

    $consumerData = $this->createTestConsumer();
    $this->clientId = $consumerData['client_id'];
    $this->clientSecret = $consumerData['client_secret'];
  }

  /**
   * Test a valid login returns an access token.
   */
  public function testValidLogin(): void {
    $response = $this->handleInProcess('/oauth/login-token', [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => $this->user->getAccountName(),
      'password' => self::USER_PASSWORD,
    ]);

    // Assert HTTP status is 200.
    $this->assertEquals(200, $response['status'], 'HTTP status should be 200.');

    // Assert access token exists in response body.
    $this->assertArrayHasKey('access_token', $response['body'], 'Login should return an access token.');
    $this->assertNotEmpty($response['body']['access_token'], 'Access token should not be empty.');
  }

  /**
   * Test an invalid login with wrong credentials.
   */
  public function testInvalidLogin(): void {
    $response = $this->handleInProcess('/oauth/login-token', [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => 'wrong_user',
      'password' => 'wrong_pass',
    ]);

    // Assert HTTP status is 400.
    $this->assertEquals(400, $response['status'], 'HTTP status should be 400.');

    // Assert access token exists in response body.
    $this->assertArrayHasKey('error', $response['body'], 'Invalid Credentials should return "invalid_grant.');
    $this->assertEquals('invalid_grant', $response['body']['error'], 'Invalid Credentials should return "invalid_grant.');
  }

  /**
   * Test login attempt with a blocked user.
   */
  public function testBlockedUserLogin(): void {
    // Block the user.
    $this->user->block();
    $this->user->save();

    $response = $this->handleInProcess('/oauth/login-token', [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => $this->user->getAccountName(),
      'password' => self::USER_PASSWORD,
    ]);

    // Assert HTTP status is 403.
    $this->assertEquals(403, $response['status'], 'HTTP status should be 403.');

    // Assert account_blocked exists in response body.
    $this->assertArrayHasKey('error', $response['body'], 'Account Blocked should return en error.');
    $this->assertEquals('account_blocked', $response['body']['error'], 'Account Blocked should return "account_blocked.');
  }

  /**
   * Test login attempt with an invalid consumer (wrong client_id).
   */
  public function testInvalidConsumer(): void {
    // On génère un client_id aléatoire qui ne correspond à aucun Consumer.
    $fakeClientId = 'nonexistent_consumer_' . uniqid();

    $response = $this->handleInProcess('/oauth/login-token', [
      'grant_type' => 'password',
      'client_id' => $fakeClientId,
      'client_secret' => 'wrong_secret',
      'username' => $this->user->getAccountName(),
      'password' => self::USER_PASSWORD,
    ]);
    // Assert HTTP status is 401.
    $this->assertEquals(401, $response['status'], 'HTTP status should be 401.');

    // Assert invalid_client exists in response body.
    $this->assertArrayHasKey('error', $response['body'], 'Client authentication failed should return an error.');
    $this->assertEquals('invalid_client', $response['body']['error'], 'Client authentication failed should return "invalid_client.');
  }

  /**
   * Test login attempt with invalid or missing public/private keys.
   *
   * A project may set the key paths in settings.php ($config, as vactory8
   * does since Redmine #71354), which wins over the stored config: the keys
   * are overridden at that level, in this process, and the request goes
   * through the HTTP kernel of the site (route, controller, simple_oauth).
   */
  public function testInvalidOrMissingKeys(): void {
    $cases = [
      'invalid paths' => ['/invalid/path/public.key', '/invalid/path/private.key'],
      'empty paths' => ['', ''],
    ];
    foreach ($cases as $case => [$public_key, $private_key]) {
      $this->overrideOauthKeys($public_key, $private_key);

      $response = $this->handleInProcess('/oauth/login-token', [
        'grant_type' => 'password',
        'client_id' => $this->clientId,
        'client_secret' => $this->clientSecret,
        'username' => $this->user->getAccountName(),
        'password' => self::USER_PASSWORD,
      ]);

      // Assert HTTP status is 500.
      $this->assertEquals(500, $response['status'], "HTTP status should be 500 ($case).");

      // Assert error exists in response body.
      $this->assertArrayHasKey('error', $response['body'], "Should return an error ($case).");
      $this->assertEquals('server_error', $response['body']['error'], "Invalid or missing keys should return server_error ($case).");
    }
  }

  /**
   * Test Drupal flood control per user (too many failed login attempts).
   */
  public function testFloodControlPerUser(): void {
    $userLimit = 3;
    $this->config('user.flood')->set('user_limit', $userLimit)->save();

    // Perform failed login attempts.
    for ($i = 0; $i < $userLimit; $i++) {
      $this->handleInProcess('/oauth/login-token', [
        'grant_type' => 'password',
        'client_id' => $this->clientId,
        'client_secret' => $this->clientSecret,
        'username' => $this->user->getAccountName(),
        'password' => 'wrong_password',
      ]);
    }

    $response = $this->handleInProcess('/oauth/login-token', [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => $this->user->getAccountName(),
      'password' => self::USER_PASSWORD,
    ]);

    // Assert HTTP status is 500.
    $this->assertEquals(400, $response['status'], 'HTTP status should be 400.');

    // Assert error exists in response body.
    $this->assertArrayHasKey('error', $response['body'], 'Should return an error.');
    $this->assertEquals('flood_control_error', $response['body']['error'], 'Should return flood_control_error .');
  }

  /**
   * Crée un Consumer OAuth de test avec un client_id et client_secret.
   */
  protected function createTestConsumer(): array {
    $clientSecret = 'test_secret_' . uniqid();
    $consumer = Consumer::create([
      'label' => 'Test Consumer',
      'client_id' => 'test_consumer_' . uniqid(),
      'description' => 'This is a test consumer created programmatically for automated tests.',
      'roles' => [],
      'confidential' => TRUE,
      'secret' => $clientSecret,
      // Simple OAuth 6: grants allowed for this client.
      'grant_types' => ['password', 'refresh_token'],
    ]);
    $consumer->save();
    return [
      'client_id' => $consumer->client_id->value,
      'client_secret' => $clientSecret,
      'entity' => $consumer,
    ];
  }

  /**
   * Overrides the OAuth key paths as settings.php does ($config).
   */
  protected function overrideOauthKeys(string $public_key, string $private_key): void {
    $GLOBALS['config']['simple_oauth.settings']['public_key'] = $public_key;
    $GLOBALS['config']['simple_oauth.settings']['private_key'] = $private_key;
    \Drupal::configFactory()->reset('simple_oauth.settings');
  }

  /**
   * Sends a POST request through the HTTP kernel of the site, in this process.
   */
  protected function handleInProcess(string $path, array $data): array {
    $request = Request::create($path, 'POST', $data, [], [], ['HTTP_ACCEPT' => 'application/json']);
    $http_kernel = $this->container->get('http_kernel');
    // A missing key file makes simple_oauth warn while it reads it
    // (file_get_contents; a notice for an empty path); on a site, it goes to
    // the log. Any other warning fails the test.
    $warnings = [];
    set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
      $warnings[] = $message;
      return TRUE;
    }, E_WARNING | E_NOTICE);
    try {
      $response = $http_kernel->handle($request);
      $http_kernel->terminate($request, $response);
    }
    finally {
      restore_error_handler();
    }
    foreach ($warnings as $warning) {
      $this->assertStringStartsWith('file_get_contents(', $warning, 'Only the read of a missing key file may warn.');
    }
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode((string) $response->getContent(), TRUE) ?: [],
    ];
  }

  /**
   * {@inheritDoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['simple_oauth.settings']);
    parent::tearDown();
  }

}
