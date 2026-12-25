<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_core\CoreCompat;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password update by one-time login code (jsonapi_user_resources).
 *
 * Goes through the HTTP kernel and the real route (PATCH
 * /api/user/{user}/password/update), as an anonymous visitor. The route is
 * closed unless settings.php reopens it; once reopened, it keeps working for
 * an account that has a password and refuses an account that has none. The
 * vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: its route subscriber is registered from its own services.yml.
 * Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\Routing\UserResourcesRouteSubscriber
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordUpdate
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class UserPasswordUpdateTest extends KernelTestBase {

  /**
   * Setting that reopens the route.
   */
  const SETTING = 'vactory_decoupled_allow_password_update';

  /**
   * Answer to a code that is not accepted.
   */
  const REFUSED = 'The password reset information is no longer valid.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'dblog',
    'serialization',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_user_resources',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->setParameter('jsonapi.base_path', '/api');
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    $definition = $services['services']['vactory_decoupled.user_resources_route_subscriber'];
    $arguments = array_map(
      static fn(string $argument) => new Reference(ltrim($argument, '@')),
      $definition['arguments'] ?? []
    );
    $container->register('vactory_decoupled.user_resources_route_subscriber', $definition['class'])
      ->setArguments($arguments)
      ->addTag('event_subscriber');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules are not enabled: load their classes.
    $loader = $this->container->get('class_loader');
    $loader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $loader->addPsr4('Drupal\\vactory_core\\', dirname(__DIR__, 4) . '/vactory_core/src');
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('user.settings')->set('verify_mail', TRUE)->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'mail' => 'admin@example.com', 'status' => 1])->save();
    User::create(['name' => 'member', 'mail' => 'member@example.com', 'pass' => 'Member-first-1', 'status' => 1])->save();
    User::create(['name' => 'federated', 'mail' => 'federated@example.com', 'status' => 1])->save();
    User::create(['name' => 'imported', 'status' => 1])->save();
    User::create(['name' => 'pending', 'status' => 0])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Without the setting, the route is closed, valid code or not.
   */
  public function testClosedByDefault(): void {
    $member = $this->account('member');
    $before = $member->getPassword();
    $response = $this->patch($member, $this->code($member));
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($before, $this->account('member')->getPassword());
  }

  /**
   * Only the boolean TRUE reopens the route.
   */
  public function testOnlyTrueReopens(): void {
    foreach ([FALSE, 1, '1', 'TRUE', ['jsonapi_user_resources.password_update']] as $value) {
      $this->reopen($value);
      $member = $this->account('member');
      $response = $this->patch($member, $this->code($member));
      $this->assertSame(403, $response->getStatusCode(), var_export($value, TRUE));
    }
  }

  /**
   * Reopened: an account with a password changes it with a valid code.
   */
  public function testReopenedAccountWithPassword(): void {
    $this->reopen();
    $member = $this->account('member');
    $before = $member->getPassword();
    $response = $this->patch($member, $this->code($member));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($member->uuid(), $this->body($response)['data']['id']);
    $after = $this->account('member');
    $this->assertNotSame($before, $after->getPassword());
    $this->assertTrue($this->container->get('password')->check('New-secret-1', $after->getPassword()));
  }

  /**
   * Reopened: an account without password is refused, whatever the code.
   */
  public function testReopenedAccountWithoutPasswordRefused(): void {
    $this->reopen();
    foreach (['federated', 'imported', 'pending'] as $name) {
      $account = $this->account($name);
      $this->assertSame('', (string) $account->getPassword(), $name);
      $response = $this->patch($account, $this->code($account));
      $this->assertSame(422, $response->getStatusCode(), $name . ': ' . $response->getContent());
      $this->assertSame(self::REFUSED, $this->body($response)['errors'][0]['detail'], $name);
      $after = $this->account($name);
      $this->assertSame('', (string) $after->getPassword(), $name);
      $this->assertSame($account->isActive(), $after->isActive(), $name);
    }
    $logged = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message'])
      ->condition('type', 'vactory_decoupled')
      ->execute()
      ->fetchCol();
    $this->assertCount(3, $logged);
  }

  /**
   * Reopened: a blocked account never used, with a password, is activated.
   *
   * This is how jsonapi_user_resources confirms a registration when the site
   * verifies e-mails: unchanged.
   */
  public function testReopenedPendingRegistrationActivated(): void {
    $this->reopen();
    User::create(['name' => 'registered', 'mail' => 'registered@example.com', 'pass' => 'Registered-1', 'status' => 0])->save();
    $account = $this->account('registered');
    $response = $this->patch($account, $this->code($account));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($this->account('registered')->isActive());
  }

  /**
   * Reopened: wrong, expired, future or malformed values answer 422, not 500.
   */
  public function testReopenedInvalidValuesRefused(): void {
    $this->reopen();
    $member = $this->account('member');
    $before = $member->getPassword();
    $code = $this->code($member);
    $old = \Drupal::time()->getRequestTime() - 2 * 86400;
    $future = \Drupal::time()->getRequestTime() + 3600;
    $cases = [
      'wrong hash' => ['hash' => 'wrong'] + $code,
      'empty hash' => ['hash' => ''] + $code,
      'hash as a list' => ['hash' => ['x']] + $code,
      'hash as a number' => ['hash' => 12] + $code,
      'expired' => $this->code($member, $old),
      'future timestamp' => $this->code($member, $future),
      'timestamp not a number' => ['timestamp' => 'abc'] + $code,
      'timestamp as a list' => ['timestamp' => [1]] + $code,
      'empty password' => ['pass' => ''] + $code,
      'password as a list' => ['pass' => ['x']] + $code,
      'without hash' => array_diff_key($code, ['hash' => 1]),
      'without timestamp' => array_diff_key($code, ['timestamp' => 1]),
      'without password' => array_diff_key($code, ['pass' => 1]),
    ];
    foreach ($cases as $case => $attributes) {
      $response = $this->patch($member, $attributes);
      $this->assertSame(422, $response->getStatusCode(), $case . ': ' . $response->getContent());
      $this->assertSame($before, $this->account('member')->getPassword(), $case);
    }
  }

  /**
   * Reopened: an unknown account answers 404.
   */
  public function testReopenedUnknownAccount(): void {
    $this->reopen();
    $member = $this->account('member');
    $response = $this->send('/api/user/5b8a3c9e-0000-4000-8000-000000000000/password/update', $this->code($member));
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Sets the setting that reopens the route, then rebuilds the router.
   */
  protected function reopen(mixed $value = TRUE): void {
    $this->setSetting(self::SETTING, $value);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Loads an account by name, from the database.
   */
  protected function account(string $name): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $accounts = $storage->loadByProperties(['name' => $name]);
    return reset($accounts);
  }

  /**
   * Attributes of a request with the one-time login code of the account.
   */
  protected function code(UserInterface $account, ?int $timestamp = NULL): array {
    $timestamp ??= \Drupal::time()->getRequestTime();
    return [
      'timestamp' => $timestamp,
      'hash' => CoreCompat::userPassRehash($account, $timestamp),
      'pass' => 'New-secret-1',
    ];
  }

  /**
   * Sends the password update of an account.
   */
  protected function patch(UserInterface $account, array $attributes): Response {
    return $this->send('/api/user/' . $account->uuid() . '/password/update', $attributes);
  }

  /**
   * Sends a password update document as an anonymous visitor.
   */
  protected function send(string $path, array $attributes): Response {
    $request = Request::create($path, 'PATCH', [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], Json::encode(['data' => ['type' => 'user--user', 'attributes' => $attributes]]));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Decodes the body of a response.
   */
  protected function body(Response $response): array {
    return (array) Json::decode((string) $response->getContent());
  }

}
