<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Flood\DatabaseBackend;
use Drupal\Core\Routing\RouteBuildEvent;
use Drupal\Core\Routing\RoutingEvents;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_core\CoreCompat;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Route;

/**
 * Limit of failed one-time login attempts, by IP address.
 *
 * Goes through the HTTP kernel and the real route GET
 * /oauth/one-time-token-check, which shares its count with
 * /oauth/one-time-token. These routes are called by the server of the front,
 * for all its visitors: failures are counted by account; the count by IP
 * address is off by default and, when turned on in settings.php, only counts
 * a trusted visitor address, as the password reset limit. The settings can
 * only be changed here: the ExistingSite test covers the default on a site.
 * The vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: its route and the password reset limit are registered from its
 * own routing.yml and services.yml. Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\OneTimeCodeFlood
 * @see \Drupal\Tests\vactory_decoupled\ExistingSite\OneTimeTokenTest
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class OneTimeTokenFloodTest extends KernelTestBase implements EventSubscriberInterface {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'image',
    'options',
    'path_alias',
    'serialization',
    'consumers',
    'simple_oauth',
    'simple_oauth_password_grant',
  ];

  /**
   * The account of the links.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $account;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The flood backend of the sites (KernelTestBase uses the memory one).
    $container->register('flood', DatabaseBackend::class)
      ->setArguments([new Reference('database'), new Reference('request_stack'), new Reference('datetime.time')]);
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    $definition = $services['services']['vactory_decoupled.jsonapi_user_flood_subscriber'];
    $container->register('vactory_decoupled.jsonapi_user_flood_subscriber', $definition['class'])
      ->setArguments(array_map(static fn(string $argument) => new Reference(ltrim($argument, '@')), $definition['arguments']));
    // Adds the route of vactory_decoupled (see onRoutes()).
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
   * Adds the check route of vactory_decoupled, from its routing.yml.
   */
  public function onRoutes(RouteBuildEvent $event): void {
    $routes = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.routing.yml'));
    $route = $routes['vactory_decoupled.one_time_token_check'];
    $event->getRouteCollection()->add('vactory_decoupled.one_time_token_check', new Route($route['path'], $route['defaults'], $route['requirements']));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $loader = $this->container->get('class_loader');
    $loader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    $loader->addPsr4('Drupal\\vactory_core\\', dirname(__DIR__, 4) . '/vactory_core/src');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('consumer');
    $this->installConfig(['system', 'user']);
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    $this->account = User::create(['name' => 'member', 'pass' => 'Member-1', 'status' => 1]);
    $this->account->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * By default, no count by address; the 6th failure on an account is 429.
   *
   * 60 failures on other accounts, from one address, even trusted, and a
   * lowered user.flood ip_limit: the link of the account still works. The
   * count by account does not depend on the address.
   */
  public function testDefaultCountsByAccountOnly(): void {
    $this->trustVisitors();
    $this->config('user.flood')->set('ip_limit', 3)->save();
    for ($uid = 1000; $uid < 1060; $uid++) {
      $this->assertSame(401, $this->check(['uid' => (string) $uid] + $this->link(), $this->visitor())->getStatusCode(), (string) $uid);
    }
    $this->assertSame(200, $this->check($this->link(), $this->visitor())->getStatusCode());

    foreach (['203.0.113.1', '203.0.113.2', '203.0.113.3', '203.0.113.4', '203.0.113.5'] as $ip) {
      $this->assertSame(401, $this->check(['hash' => 'wrong'] + $this->link(), $this->visitor($ip))->getStatusCode(), $ip);
    }
    $response = $this->check($this->link(), $this->visitor('203.0.113.6'));
    $this->assertSame(429, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('21600', $response->headers->get('Retry-After'));
  }

  /**
   * Turned on, the count by address only counts a trusted visitor address.
   */
  public function testIpLimitForTrustedVisitorAddress(): void {
    $this->trustVisitors(['ip_limit' => 3, 'ip_window' => 600]);
    // The server of the front, direct or through the proxy: never counted.
    $front = [
      ['REMOTE_ADDR' => '10.0.0.9'],
      ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.9'],
    ];
    foreach ($front as $n => $server) {
      for ($uid = 1000; $uid < 1010; $uid++) {
        $this->assertSame(401, $this->check(['uid' => (string) $uid] + $this->link(), $server)->getStatusCode(), "$n: $uid");
      }
    }
    $this->assertSame(200, $this->check($this->link(), $front[1])->getStatusCode());

    foreach (['1100', '1101', '1102'] as $uid) {
      $this->assertSame(401, $this->check(['uid' => $uid] + $this->link(), $this->visitor())->getStatusCode(), $uid);
    }
    $response = $this->check($this->link(), $this->visitor());
    $this->assertSame(429, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('600', $response->headers->get('Retry-After'));
    // Another visitor is not blocked.
    $this->assertSame(200, $this->check($this->link(), $this->visitor('203.0.113.77'))->getStatusCode());
  }

  /**
   * Turns the reverse proxy on, with the server of the front listed.
   *
   * @param array $one_time_token
   *   Settings of the one-time login limit, none by default.
   */
  protected function trustVisitors(array $one_time_token = []): void {
    $this->setSetting('reverse_proxy', TRUE);
    $this->setSetting('reverse_proxy_addresses', ['10.0.0.1']);
    $this->setSetting('vactory_decoupled_user_flood', array_filter([
      'one_time_token' => $one_time_token,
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
   * The parameters of a valid one-time login link of the account.
   */
  protected function link(): array {
    $timestamp = \Drupal::time()->getRequestTime();
    return [
      'uid' => (string) $this->account->id(),
      'timestamp' => (string) $timestamp,
      'hash' => CoreCompat::userPassRehash($this->account, $timestamp),
    ];
  }

  /**
   * Checks a one-time login link.
   */
  protected function check(array $query, array $server): Response {
    $request = Request::create('/oauth/one-time-token-check', 'GET', $query + ['_format' => 'json'], [], [], $server + ['HTTP_ACCEPT' => 'application/json']);
    return $this->container->get('http_kernel')->handle($request);
  }

}
