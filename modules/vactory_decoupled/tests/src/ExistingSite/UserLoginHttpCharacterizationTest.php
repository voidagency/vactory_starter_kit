<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Characterization of the cookie login over HTTP (user.login.http).
 *
 * Login, session status and logout in JSON, and the espace privé login page
 * (Redmine #72180, before simple_oauth 6 and social_auth 4). The behavior of
 * core is checked without vactory_admin_hardening, which closes the login and
 * password routes (Redmine #73383).
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class UserLoginHttpCharacterizationTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_espace_prive',
    'vactory_admin_hardening',
  ];

  /**
   * Password of the test account.
   */
  private const PASSWORD = 'Test-Pass-72180!';

  /**
   * Whether this test uninstalled vactory_admin_hardening.
   */
  private bool $hardeningUninstalled = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No reCAPTCHA on the login routes for the test.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    try {
      if ($this->hardeningUninstalled) {
        $this->container->get('module_installer')->install(['vactory_admin_hardening']);
        $this->container = \Drupal::getContainer();
      }
    }
    finally {
      parent::tearDown();
    }
  }

  /**
   * With vactory_admin_hardening, login and password answer 403.
   *
   * The session status stays open.
   */
  public function testClosedByAdminHardening(): void {
    $account = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $login = $this->send('POST', $this->path('user.login.http'), new CookieJar(), [
      'name' => $account->getAccountName(),
      'pass' => self::PASSWORD,
    ]);
    $this->assertSame(403, $login['status'], $login['raw']);
    $pass = $this->send('POST', $this->path('user.pass.http'), new CookieJar(), [
      'name' => $account->getAccountName(),
    ]);
    $this->assertSame(403, $pass['status'], $pass['raw']);
    $this->assertSame('0', $this->send('GET', $this->path('user.login_status.http'), new CookieJar())['raw']);
  }

  /**
   * Login, status, logout; wrong password and blocked account refused.
   */
  public function testLoginStatusLogout(): void {
    $this->withoutAdminHardening();
    $account = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    $jar = new CookieJar();

    $this->assertSame('0', $this->send('GET', $this->path('user.login_status.http'), $jar)['raw']);

    $login = $this->send('POST', $this->path('user.login.http'), $jar, [
      'name' => $account->getAccountName(),
      'pass' => self::PASSWORD,
    ]);
    $this->assertSame(200, $login['status'], $login['raw']);
    $this->assertSame((string) $account->id(), (string) $login['body']['current_user']['uid']);
    $this->assertNotEmpty($login['body']['csrf_token']);
    $this->assertNotEmpty($login['body']['logout_token']);
    $this->assertSame('1', $this->send('GET', $this->path('user.login_status.http'), $jar)['raw']);

    $logout = $this->send('POST', $this->path('user.logout.http', ['token' => $login['body']['logout_token']]), $jar);
    $this->assertSame(204, $logout['status'], $logout['raw']);
    $this->assertSame('0', $this->send('GET', $this->path('user.login_status.http'), $jar)['raw']);

    $wrong = $this->send('POST', $this->path('user.login.http'), new CookieJar(), [
      'name' => $account->getAccountName(),
      'pass' => 'wrong',
    ]);
    $this->assertSame(400, $wrong['status'], $wrong['raw']);

    $account->block()->save();
    $blocked = $this->send('POST', $this->path('user.login.http'), new CookieJar(), [
      'name' => $account->getAccountName(),
      'pass' => self::PASSWORD,
    ]);
    $this->assertSame(400, $blocked['status'], $blocked['raw']);
  }

  /**
   * The espace privé login page answers.
   */
  public function testEspacePriveLoginPage(): void {
    $page = $this->send('GET', $this->path('vactory_espace_prive.login', [], NULL), new CookieJar());
    $this->assertSame(200, $page['status']);
    $this->assertStringContainsString('user-login-form', $page['raw']);
  }

  /**
   * Uninstalls vactory_admin_hardening for the test; tearDown() reinstalls it.
   */
  private function withoutAdminHardening(): void {
    if ($this->container->get('module_handler')->moduleExists('vactory_admin_hardening')) {
      $this->container->get('module_installer')->uninstall(['vactory_admin_hardening']);
      $this->container = \Drupal::getContainer();
      $this->hardeningUninstalled = TRUE;
    }
  }

  /**
   * Path of a route, with the language prefix of the site.
   */
  private function path(string $route, array $query = [], ?string $format = 'json'): string {
    if ($format) {
      $query['_format'] = $format;
    }
    return Url::fromRoute($route, [], ['query' => $query])->toString();
  }

  /**
   * Sends a request with the cookie jar, JSON body when given.
   */
  private function send(string $method, string $path, CookieJar $jar, ?array $json = NULL): array {
    $options = ['cookies' => $jar, 'http_errors' => FALSE, 'allow_redirects' => FALSE];
    if ($json !== NULL) {
      $options['json'] = $json;
    }
    $response = \Drupal::httpClient()->request($method, $this->baseUrl . $path, $options);
    $raw = (string) $response->getBody();
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode($raw, TRUE) ?? [],
      'raw' => $raw,
    ];
  }

}
