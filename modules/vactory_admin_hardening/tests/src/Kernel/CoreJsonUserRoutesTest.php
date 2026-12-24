<?php

namespace Drupal\Tests\vactory_admin_hardening\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\rest\Entity\RestResourceConfig;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the core JSON login, password and registration routes over HTTP.
 *
 * The requests go through the HTTP kernel, as a client calling
 * "/user/login?_format=json" does.
 *
 * @group vactory_admin_hardening
 */
#[RunTestsInSeparateProcesses]
class CoreJsonUserRoutesTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'serialization',
    'rest',
    'vactory_admin_hardening',
  ];

  /**
   * Password of the test account.
   */
  private const PASSWORD = 'Test-Pass-73383!';

  /**
   * The test account.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->set('verify_mail', FALSE)
      ->save();
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    $this->account = User::create([
      'name' => 'member',
      'mail' => 'member@example.com',
      'pass' => self::PASSWORD,
      'status' => 1,
    ]);
    $this->account->save();
    // REST registration, as a site that enables the resource.
    RestResourceConfig::create([
      'id' => 'user_registration',
      'plugin_id' => 'user_registration',
      'granularity' => RestResourceConfig::RESOURCE_GRANULARITY,
      'configuration' => [
        'methods' => ['POST'],
        'formats' => ['json'],
        'authentication' => ['cookie'],
      ],
    ])->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('restful post user_registration')->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Login, password reset mail and registration answer 403.
   */
  public function testDeniedByDefault(): void {
    $this->assertSame(403, $this->post('/user/login', ['name' => 'member', 'pass' => self::PASSWORD]));
    $this->assertSame(403, $this->post('/user/password', ['name' => 'member']));
    $this->assertCount(0, $this->getMails(), 'No password reset mail is sent');
    $this->assertSame(403, $this->post('/user/register', $this->registration()));
    $this->assertEmpty($this->userStorage()->loadByProperties(['name' => 'newcomer']), 'No account is created');
  }

  /**
   * Spellings of the query parameter that PHP turns into "_format".
   *
   * PHP replaces "." and " " in a parameter name by "_", drops leading
   * spaces, and decodes the name first ("%2E" is ".", "%66" is "f").
   */
  public static function formatVariantProvider(): array {
    $cases = [];
    foreach (['/user/login', '/user/password'] as $path) {
      foreach (['.format=json', '%2Eformat=json', '+_format=json', '_%66ormat=json'] as $query) {
        $cases["$path?$query"] = [$path, $query];
      }
    }
    return $cases;
  }

  /**
   * The refusal holds whatever spelling of "_format" reaches the route.
   *
   * The routes are denied by name, so a request that core routes to them is
   * denied, however the parameter is written.
   */
  #[DataProvider('formatVariantProvider')]
  public function testFormatVariantsDenied(string $path, string $query): void {
    $body = $path === '/user/login' ? ['name' => 'member', 'pass' => self::PASSWORD] : ['name' => 'member'];
    $request = Request::create($path . '?' . $query, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    // Request::create() parses the query with parse_str(), which normalizes
    // the names as PHP does for $_GET.
    $this->assertSame(['_format' => 'json'], $request->query->all(), 'PHP normalizes the name to _format');
    $this->assertSame(403, $this->container->get('http_kernel')->handle($request)->getStatusCode());
    $this->assertCount(0, $this->getMails(), 'No password reset mail is sent');
  }

  /**
   * Control: with the routes reopened, the same requests reach core.
   */
  #[DataProvider('formatVariantProvider')]
  public function testFormatVariantsReachCoreWhenReopened(string $path, string $query): void {
    $this->reopen(TRUE);
    $body = $path === '/user/login' ? ['name' => 'member', 'pass' => self::PASSWORD] : ['name' => 'member'];
    $request = Request::create($path . '?' . $query, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    $this->assertSame(200, $this->container->get('http_kernel')->handle($request)->getStatusCode());
  }

  /**
   * The HTML forms and the session status stay open.
   */
  public function testFormsAndStatusOpen(): void {
    $this->assertSame(200, $this->get('/user/login'));
    $this->assertSame(200, $this->get('/user/password'));
    $this->assertSame(200, $this->get('/user/login_status?_format=json'));
  }

  /**
   * TRUE in settings.php gives back the behavior of core.
   */
  public function testReopenedAll(): void {
    $this->reopen(TRUE);
    $this->assertSame(200, $this->post('/user/password', ['name' => 'member']));
    $this->assertCount(1, $this->getMails(['id' => 'user_password_reset']), 'The password reset mail is sent');
    $this->assertSame(200, $this->post('/user/register', $this->registration()));
    $this->assertNotEmpty($this->userStorage()->loadByProperties(['name' => 'newcomer']), 'The account is created');
    $this->assertSame(400, $this->post('/user/login', ['name' => 'member', 'pass' => 'wrong']));
    $this->assertSame(200, $this->post('/user/login', ['name' => 'member', 'pass' => self::PASSWORD]));
  }

  /**
   * A list in settings.php reopens only the routes it names.
   *
   * The password route stays denied to the user who just logged in: the
   * refusal is for everyone, anonymous or not.
   */
  public function testReopenedByName(): void {
    $this->reopen(['user.login.http']);
    $this->assertSame(403, $this->post('/user/register', $this->registration()));
    $this->assertSame(200, $this->post('/user/login', ['name' => 'member', 'pass' => self::PASSWORD]));
    $this->assertSame((int) $this->account->id(), (int) $this->container->get('current_user')->id(), 'The member is logged in');
    $this->assertSame(403, $this->post('/user/password', ['name' => 'member']));
    $this->assertCount(0, $this->getMails(), 'No password reset mail is sent');
  }

  /**
   * Without the module, core answers as usual.
   */
  public function testOpenWithoutModule(): void {
    $this->container->get('module_installer')->uninstall(['vactory_admin_hardening']);
    $this->assertSame(200, $this->post('/user/password', ['name' => 'member']));
    $this->assertCount(1, $this->getMails(['id' => 'user_password_reset']), 'The password reset mail is sent');
  }

  /**
   * Sets the settings.php value and rebuilds the router, as "drush cr" does.
   */
  private function reopen(mixed $value): void {
    $this->setSetting('vactory_admin_hardening_allow_core_json_user_routes', $value);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Posts a JSON body to a core user route, as an API client does.
   *
   * @return int
   *   The HTTP status.
   */
  private function post(string $path, array $body): int {
    $request = Request::create($path . '?_format=json', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($body));
    return $this->container->get('http_kernel')->handle($request)->getStatusCode();
  }

  /**
   * Gets a page.
   *
   * @return int
   *   The HTTP status.
   */
  private function get(string $path): int {
    return $this->container->get('http_kernel')->handle(Request::create($path))->getStatusCode();
  }

  /**
   * A REST registration body.
   */
  private function registration(): array {
    return [
      'name' => [['value' => 'newcomer']],
      'mail' => [['value' => 'newcomer@example.com']],
      'pass' => [['value' => self::PASSWORD]],
    ];
  }

  /**
   * The user storage.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The storage, with its static cache reset.
   */
  private function userStorage() {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    return $storage;
  }

}
