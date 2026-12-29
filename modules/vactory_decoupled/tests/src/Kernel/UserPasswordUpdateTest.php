<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Flood\DatabaseBackend;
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
 * /api/user/{user}/password/update), as an anonymous visitor, as the
 * "forgotten password" widget of the Next fronts. The route stays open: it
 * works for an account that has a password, refuses an account that has
 * none, and limits failed attempts by account (by trusted visitor address
 * when set, as the password reset limit). The
 * vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: its route subscriber is registered from its own services.yml.
 * Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\Routing\UserResourcesRouteSubscriber
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordUpdate
 * @see \Drupal\vactory_decoupled\OneTimeCodeFlood
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class UserPasswordUpdateTest extends KernelTestBase {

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
    // The flood backend of the sites (KernelTestBase uses the memory one).
    $container->register('flood', DatabaseBackend::class)
      ->setArguments([new Reference('database'), new Reference('request_stack'), new Reference('datetime.time')]);
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    $definition = $services['services']['vactory_decoupled.user_resources_route_subscriber'];
    $arguments = array_map(
      static fn(string $argument) => new Reference(ltrim($argument, '@')),
      $definition['arguments'] ?? []
    );
    $container->register('vactory_decoupled.user_resources_route_subscriber', $definition['class'])
      ->setArguments($arguments)
      ->addTag('event_subscriber');
    // The password reset limit: trusted visitor address and IP limit, read
    // by the resource (not subscribed: the reset route is not tested here).
    $definition = $services['services']['vactory_decoupled.jsonapi_user_flood_subscriber'];
    $container->register('vactory_decoupled.jsonapi_user_flood_subscriber', $definition['class'])
      ->setArguments(array_map(static fn(string $argument) => new Reference(ltrim($argument, '@')), $definition['arguments']));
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
   * Open by default: an account with a password changes it with a valid code.
   */
  public function testAccountWithPassword(): void {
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
   * An account without password is refused, whatever the code.
   */
  public function testAccountWithoutPasswordRefused(): void {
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
   * A blocked account never used, with a password, is activated.
   *
   * This is how jsonapi_user_resources confirms a registration when the site
   * verifies e-mails: unchanged.
   */
  public function testPendingRegistrationActivated(): void {
    User::create(['name' => 'registered', 'mail' => 'registered@example.com', 'pass' => 'Registered-1', 'status' => 0])->save();
    $account = $this->account('registered');
    $response = $this->patch($account, $this->code($account));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertTrue($this->account('registered')->isActive());
  }

  /**
   * Wrong, expired, future or malformed values answer 422, not 500.
   *
   * The limit of failed attempts is raised: it is tested below.
   */
  public function testInvalidValuesRefused(): void {
    $this->config('user.flood')->set('user_limit', 100)->save();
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
   * An unknown account answers 404.
   */
  public function testUnknownAccount(): void {
    $member = $this->account('member');
    $response = $this->send('/api/user/5b8a3c9e-0000-4000-8000-000000000000/password/update', $this->code($member));
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * The 6th attempt after 5 failures on an account answers 429.
   *
   * Even with a valid code, with the limit of core's login (user.flood:
   * user_limit, 5 by default). The password is not changed.
   */
  public function testAccountLimit(): void {
    $member = $this->account('member');
    $before = $member->getPassword();
    for ($i = 1; $i <= 5; $i++) {
      $response = $this->patch($member, ['hash' => 'wrong-' . $i] + $this->code($member));
      $this->assertSame(422, $response->getStatusCode(), $i . ': ' . $response->getContent());
    }
    $response = $this->patch($member, $this->code($member));
    $this->assertSame(429, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('21600', $response->headers->get('Retry-After'));
    $this->assertSame($before, $this->account('member')->getPassword());

    // Another account is not blocked.
    User::create(['name' => 'other', 'pass' => 'Other-1', 'status' => 1])->save();
    $other = $this->account('other');
    $this->assertSame(200, $this->patch($other, $this->code($other))->getStatusCode());
  }

  /**
   * Failures of accounts without password count as well.
   */
  public function testAccountWithoutPasswordCounted(): void {
    $federated = $this->account('federated');
    for ($i = 1; $i <= 5; $i++) {
      $this->assertSame(422, $this->patch($federated, $this->code($federated))->getStatusCode());
    }
    $this->assertSame(429, $this->patch($federated, $this->code($federated))->getStatusCode());
  }

  /**
   * By default, failures are counted by account only, not by address.
   *
   * The front relays this route from its server, for all its visitors. 60
   * failures on other accounts from one address, even a trusted one, with a
   * lowered user.flood ip_limit: the account still changes its password. The
   * count by account does not depend on the address.
   */
  public function testDefaultCountsByAccountOnly(): void {
    $this->trustVisitors();
    $this->config('user.flood')->set('ip_limit', 3)->save();
    for ($i = 1; $i <= 60; $i++) {
      User::create(['name' => "visitor$i", 'pass' => 'Visitor-1', 'status' => 1])->save();
      $account = $this->account("visitor$i");
      $response = $this->patch($account, ['hash' => 'wrong'] + $this->code($account), $this->visitor());
      $this->assertSame(422, $response->getStatusCode(), $i . ': ' . $response->getContent());
    }
    $member = $this->account('member');
    $this->assertSame(200, $this->patch($member, $this->code($member), $this->visitor())->getStatusCode());

    $member = $this->account('member');
    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4', '203.0.113.5'] as $ip) {
      $this->assertSame(422, $this->patch($member, ['hash' => 'wrong'] + $this->code($member), $this->visitor($ip))->getStatusCode(), $ip);
    }
    $response = $this->patch($member, $this->code($member), $this->visitor('203.0.113.6'));
    $this->assertSame(429, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Turned on, the count by address only counts a trusted visitor address.
   */
  public function testIpLimitForTrustedVisitorAddress(): void {
    $this->trustVisitors(['ip_limit' => 3, 'ip_window' => 600]);
    // The server of the front, direct or through the proxy: never counted.
    foreach ([['REMOTE_ADDR' => '10.0.0.9'], ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.9']] as $n => $server) {
      foreach (['federated', 'imported', 'pending', 'admin'] as $name) {
        $account = $this->account($name);
        $this->assertSame(422, $this->patch($account, $this->code($account), $server)->getStatusCode(), "$n: $name");
      }
    }
    foreach (['federated', 'imported', 'pending'] as $name) {
      $account = $this->account($name);
      $this->assertSame(422, $this->patch($account, $this->code($account), $this->visitor())->getStatusCode(), $name);
    }
    $member = $this->account('member');
    $before = $member->getPassword();
    $response = $this->patch($member, $this->code($member), $this->visitor());
    $this->assertSame(429, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('600', $response->headers->get('Retry-After'));
    $this->assertSame($before, $this->account('member')->getPassword());
    // Another visitor is not blocked.
    $response = $this->patch($member, $this->code($member), $this->visitor('203.0.113.77'));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Turns the reverse proxy on, with the server of the front listed.
   *
   * @param array $password_update
   *   Settings of the password update limit, none by default.
   */
  protected function trustVisitors(array $password_update = []): void {
    $this->setSetting('reverse_proxy', TRUE);
    $this->setSetting('reverse_proxy_addresses', ['10.0.0.1']);
    $this->setSetting('vactory_decoupled_user_flood', array_filter([
      'password_update' => $password_update,
      'server_addresses' => ['10.0.0.9'],
    ]));
  }

  /**
   * Server values of a request of a visitor, through the proxy.
   */
  protected function visitor(string $ip = '203.0.113.5'): array {
    return ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => $ip];
  }

  /**
   * A success clears the failures of the account.
   */
  public function testSuccessClearsAccountFailures(): void {
    for ($round = 1; $round <= 2; $round++) {
      $member = $this->account('member');
      for ($i = 1; $i <= 4; $i++) {
        $this->assertSame(422, $this->patch($member, ['hash' => 'wrong'] + $this->code($member))->getStatusCode(), $round . '.' . $i);
      }
      $response = $this->patch($member, $this->code($member));
      $this->assertSame(200, $response->getStatusCode(), $round . ': ' . $response->getContent());
    }
  }

  /**
   * Refusals are logged with the account and the IP address, never the code.
   */
  public function testRefusalsLogged(): void {
    $member = $this->account('member');
    $code = $this->code($member);
    for ($i = 1; $i <= 6; $i++) {
      $this->patch($member, ['hash' => 'wrong-hash-' . $i] + $code);
    }
    $rows = $this->container->get('database')->select('watchdog', 'w')
      ->fields('w', ['message', 'variables'])
      ->condition('type', 'vactory_decoupled')
      ->execute()
      ->fetchAll();
    $this->assertCount(6, $rows);
    $messages = [];
    foreach ($rows as $row) {
      $variables = unserialize($row->variables, ['allowed_classes' => FALSE]);
      $messages[] = strtr($row->message, $variables);
      $this->assertSame((string) $member->id(), $variables['@uid']);
      $this->assertSame('127.0.0.1', $variables['@ip']);
    }
    $this->assertStringContainsString('code refused', $messages[0]);
    $this->assertStringContainsString('too many failed attempts', $messages[5]);
    $printed = implode("\n", $messages);
    $this->assertStringNotContainsString('wrong-hash', $printed);
    $this->assertStringNotContainsString((string) $code['timestamp'], $printed);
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
  protected function patch(UserInterface $account, array $attributes, array $server = []): Response {
    return $this->send('/api/user/' . $account->uuid() . '/password/update', $attributes, $server);
  }

  /**
   * Sends a password update document as an anonymous visitor.
   */
  protected function send(string $path, array $attributes, array $server = []): Response {
    $request = Request::create($path, 'PATCH', [], [], [], $server + [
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
