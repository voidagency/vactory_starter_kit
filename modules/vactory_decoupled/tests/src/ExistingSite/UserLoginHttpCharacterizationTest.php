<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Characterization of the cookie login over HTTP (user.login.http).
 *
 * The JSON login and password routes of core answer 403 with
 * vactory_admin_hardening, on the login path of the espace privé too
 * (Redmine #73383). The behavior of core when they are reopened is covered by
 * the kernel test CoreJsonUserRoutesTest of vactory_admin_hardening. Before
 * that, this test froze the login, status and logout in JSON (Redmine #72180).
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
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (Settings::get('vactory_admin_hardening_allow_core_json_user_routes')) {
      $this->markTestSkipped('The site reopens core JSON user routes in settings.php.');
    }
    // No reCAPTCHA on the login routes for the test.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
  }

  /**
   * Login and password answer 403, on the espace privé login path too.
   *
   * The session status stays open.
   */
  public function testClosedByAdminHardening(): void {
    $account = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    // vactory_espace_prive moves the JSON login route to its login path.
    $this->assertSame(
      $this->path('vactory_espace_prive.login', [], NULL),
      $this->path('user.login.http', [], NULL),
      'The JSON login route is on the espace privé login path',
    );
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
   * The espace privé login page answers.
   */
  public function testEspacePriveLoginPage(): void {
    $page = $this->send('GET', $this->path('vactory_espace_prive.login', [], NULL), new CookieJar());
    $this->assertSame(200, $page['status']);
    $this->assertStringContainsString('user-login-form', $page['raw']);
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
