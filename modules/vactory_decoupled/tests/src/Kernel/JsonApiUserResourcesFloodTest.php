<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password reset and registration through JSON:API (jsonapi_user_resources).
 *
 * Goes through the HTTP kernel and the real routes (POST
 * /api/user/password/reset, POST /api/user/register), as an anonymous
 * visitor: limit of attempts per account (e-mail or name), optional limit per
 * client IP address, same answer to a reset whatever the account. The
 * vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: its services are registered from its own services.yml.
 * Redmine #73384.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\JsonApiUserFloodSubscriber
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordReset
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiUserResourcesFloodTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * Services of vactory_decoupled.services.yml under test.
   */
  const SERVICES = [
    'vactory_decoupled.jsonapi_user_flood_subscriber',
    'vactory_decoupled.user_resources_route_subscriber',
    'vactory_decoupled.user_registration_fields_subscriber',
    'vactory_decoupled.user_registration_roles_subscriber',
  ];

  /**
   * Body of every accepted reset request.
   */
  const RESET_ACCEPTED = [
    'data' => [],
    'meta' => ['message' => 'If an active account matches, a password reset e-mail has been sent.'],
  ];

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
    foreach (self::SERVICES as $id) {
      if (!isset($services['services'][$id])) {
        continue;
      }
      $definition = $services['services'][$id];
      $arguments = array_map(
        static fn(string $argument) => new Reference(ltrim($argument, '@')),
        $definition['arguments'] ?? []
      );
      $container->register($id, $definition['class'])
        ->setArguments($arguments)
        ->addTag('event_subscriber');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->set('verify_mail', FALSE)
      ->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create([
      'uid' => 1,
      'name' => 'admin',
      'mail' => 'admin@example.com',
      'pass' => 'Admin-first-1',
      'status' => 1,
    ])->save();
    User::create(['name' => 'member', 'mail' => 'member@example.com', 'pass' => 'Member-first-1', 'status' => 1])->save();
    User::create(['name' => 'blocked', 'mail' => 'blocked@example.com', 'status' => 0])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Reset for an active account: 202, mail sent to the account.
   */
  public function testResetExistingMail(): void {
    $response = $this->postReset('member@example.com');
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(self::RESET_ACCEPTED, $this->body($response));
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $this->assertSame('member@example.com', $mails[0]['to']);
    $this->assertSame('user_password_reset', $mails[0]['id']);
  }

  /**
   * Reset by name for an active account: same answer, mail sent.
   */
  public function testResetByName(): void {
    $response = $this->post('/api/user/password/reset', [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => ['name' => 'member'],
      ],
    ]);
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(self::RESET_ACCEPTED, $this->body($response));
    $this->assertCount(1, $this->getMails());
  }

  /**
   * Unknown and blocked accounts get the same answer, without mail.
   */
  public function testResetSameAnswerForEveryAccount(): void {
    $expected = $this->postReset('member@example.com');
    foreach (['nobody@example.com', 'blocked@example.com'] as $mail) {
      $response = $this->postReset($mail);
      $this->assertSame($expected->getStatusCode(), $response->getStatusCode(), $mail);
      $this->assertSame((string) $expected->getContent(), (string) $response->getContent(), $mail);
    }
    $this->assertCount(1, $this->getMails());
  }

  /**
   * An account without local password gets the same answer, without mail.
   *
   * Account created by an identity provider or an import: its reset link
   * would lead nowhere (password/update and /oauth/one-time-token refuse it).
   * A warning is logged on the vactory_decoupled channel, without the
   * account. Redmine #73573.
   */
  public function testResetAccountWithoutLocalPassword(): void {
    User::create(['name' => 'federated', 'mail' => 'federated@example.com', 'status' => 1])->save();
    $expected = $this->postReset('member@example.com');
    $this->assertCount(1, $this->getMails());
    foreach (['federated@example.com', 'Federated@Example.COM'] as $mail) {
      $response = $this->postReset($mail);
      $this->assertSame($expected->getStatusCode(), $response->getStatusCode(), $mail);
      $this->assertSame((string) $expected->getContent(), (string) $response->getContent(), $mail);
    }
    $response = $this->postResetByName('federated');
    $this->assertSame($expected->getStatusCode(), $response->getStatusCode());
    $this->assertSame((string) $expected->getContent(), (string) $response->getContent());
    $this->assertCount(1, $this->getMails(), 'No mail for an account without local password.');
    $rows = $this->container->get('database')
      ->query("SELECT message, variables FROM {watchdog} WHERE type = 'vactory_decoupled'")
      ->fetchAll(FetchAs::Associative);
    $this->assertCount(3, $rows);
    $message = strtr($rows[0]['message'], unserialize($rows[0]['variables'], ['allowed_classes' => FALSE]));
    $this->assertSame('Password reset requested for an account without local password, no mail sent.', $message);
    $this->assertStringNotContainsStringIgnoringCase('federated', serialize($rows));
  }

  /**
   * A reset without name nor mail is still refused.
   */
  public function testResetWithoutAccountRefused(): void {
    $response = $this->post('/api/user/password/reset', [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => (object) [],
      ],
    ]);
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $this->assertStringContainsString('Missing name or mail', (string) $response->getContent());
  }

  /**
   * The 5th reset for an e-mail is accepted, the 6th refused with 429.
   */
  public function testResetLimitPerMail(): void {
    for ($i = 1; $i <= 5; $i++) {
      $response = $this->postReset('member@example.com');
      $this->assertSame(202, $response->getStatusCode(), "Request $i");
    }
    $this->assertCount(5, $this->getMails());
    $this->assertTooManyRequests($this->postReset('member@example.com'), 3600);
    // Case and surrounding spaces make no other count.
    $this->assertTooManyRequests($this->postReset(' Member@Example.COM '), 3600);
    $this->assertCount(5, $this->getMails(), 'No mail over the limit.');

    // Another account is not touched.
    $this->assertSame(202, $this->postReset('admin@example.com')->getStatusCode());
    $this->assertCount(6, $this->getMails());
  }

  /**
   * Resets for an unknown e-mail are counted, with the same answer.
   */
  public function testResetUnknownMailCounted(): void {
    for ($i = 1; $i <= 5; $i++) {
      $response = $this->postReset('nobody@example.com');
      $this->assertSame(202, $response->getStatusCode(), "Request $i");
      $this->assertSame(self::RESET_ACCEPTED, $this->body($response));
    }
    $this->assertTooManyRequests($this->postReset('nobody@example.com'), 3600);
    $this->assertTooManyRequests($this->postReset('NOBODY@example.com'), 3600);
  }

  /**
   * The 5th registration for an e-mail is handled, the 6th refused.
   */
  public function testRegistrationLimitPerMail(): void {
    $response = $this->postRegistration('visitor1', 'visitor@example.com');
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    for ($i = 2; $i <= 5; $i++) {
      $response = $this->postRegistration("visitor$i", 'Visitor@example.com');
      $this->assertSame(422, $response->getStatusCode(), "Request $i: e-mail already taken.");
    }
    $this->assertTooManyRequests($this->postRegistration('visitor6', 'visitor@example.com'), 3600);

    // Another e-mail is not touched.
    $response = $this->postRegistration('other', 'other@example.com');
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * A name or mail that is not a non-empty string is refused, without mail.
   */
  public function testNonStringAccountRefused(): void {
    $cases = [
      'mail list' => ['mail' => ['member@example.com']],
      'name list' => ['name' => ['member']],
      'name integer' => ['name' => 123],
      'decoy mail, name list' => ['mail' => 'decoy@example.com', 'name' => ['member']],
      'empty mail' => ['mail' => ''],
      'empty name, valid mail' => ['mail' => 'member@example.com', 'name' => ' '],
    ];
    foreach ($cases as $case => $attributes) {
      for ($i = 1; $i <= 6; $i++) {
        $response = $this->post('/api/user/password/reset', [
          'data' => ['type' => 'user--password-reset', 'attributes' => $attributes],
        ]);
        $this->assertSame(422, $response->getStatusCode(), "$case, request $i: " . $response->getContent());
      }
    }
    $this->assertSame([], $this->getMails());
    $response = $this->post('/api/user/register', [
      'data' => [
        'type' => 'user--user',
        'attributes' => ['name' => 'visitor', 'mail' => ['visitor@example.com'], 'pass' => 'Visitor-secret-1'],
      ],
    ]);
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Two spellings of the same account share the per-account limit.
   *
   * The account is also counted by its id, with the limit of core's password
   * form (user.flood: user_limit per user_window, counter
   * user.password_request_user). Over it the answer stays the same, without
   * mail. SQLite cannot show the MySQL collation case (accents, full width
   * characters loading the same account): name and mail stand for it here.
   */
  public function testResetLimitPerAccountAcrossSpellings(): void {
    $this->config('user.flood')->set('user_limit', 4)->set('user_window', 7200)->save();
    for ($i = 1; $i <= 3; $i++) {
      $this->assertSame(202, $this->postReset('member@example.com')->getStatusCode(), "Mail $i");
      $response = $this->postResetByName('member');
      $this->assertSame(202, $response->getStatusCode(), "Name $i");
      $this->assertSame(self::RESET_ACCEPTED, $this->body($response));
    }
    $this->assertCount(4, $this->getMails(), 'No mail over the per-account limit.');
    // Core's counter of the account holds the 4 mails sent.
    $flood = $this->container->get('flood');
    $this->assertTrue($flood->isAllowed('user.password_request_user', 5, 7200, $this->memberId()));
    $this->assertFalse($flood->isAllowed('user.password_request_user', 4, 7200, $this->memberId()));
    $rows = $this->container->get('database')
      ->query("SELECT message, variables FROM {watchdog} WHERE type = 'vactory_decoupled'")
      ->fetchAll(FetchAs::Associative);
    $this->assertNotEmpty($rows);
    $this->assertStringNotContainsStringIgnoringCase('member@example.com', serialize($rows));
  }

  /**
   * A failure while sending the mail is logged, the answer stays 202.
   */
  public function testMailFailureKeepsAnswer(): void {
    $GLOBALS['config']['system.mail']['interface']['default'] = 'vactory_missing_mailer';
    $this->container->get('config.factory')->reset('system.mail');
    $response = $this->postReset('member@example.com');
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame(self::RESET_ACCEPTED, $this->body($response));
    $count = $this->container->get('database')
      ->query("SELECT COUNT(*) FROM {watchdog} WHERE type = 'user' AND severity = 3")
      ->fetchField();
    $this->assertSame(1, (int) $count);
  }

  /**
   * The refusal is logged without the e-mail, the IP address is not counted.
   */
  public function testRefusalLogged(): void {
    for ($i = 1; $i <= 6; $i++) {
      $this->postReset('member@example.com');
    }
    $rows = $this->container->get('database')
      ->query("SELECT message, variables, severity FROM {watchdog} WHERE type = 'vactory_decoupled'")
      ->fetchAll(FetchAs::Associative);
    $this->assertCount(1, $rows);
    $message = strtr($rows[0]['message'], unserialize($rows[0]['variables'], ['allowed_classes' => FALSE]));
    $this->assertSame('Too many password_reset requests (account limit: 5 per 3600 seconds), request refused.', $message);
    $this->assertSame('4', (string) $rows[0]['severity'], 'Warning.');
    $all = $this->container->get('database')
      ->query("SELECT message, variables FROM {watchdog} WHERE type <> 'user'")
      ->fetchAll(FetchAs::Associative);
    $this->assertStringNotContainsStringIgnoringCase('member@example.com', serialize($all));
  }

  /**
   * Limits and windows come from settings.php; 0 turns the count off.
   */
  public function testSettings(): void {
    $this->setSetting('vactory_decoupled_user_flood', [
      'password_reset' => ['limit' => 2, 'window' => 60],
      'registration' => ['limit' => 0],
    ]);
    $this->postReset('member@example.com');
    $this->postReset('member@example.com');
    $this->assertTooManyRequests($this->postReset('member@example.com'), 60);
    for ($i = 1; $i <= 7; $i++) {
      $this->assertNotSame(429, $this->postRegistration("visitor$i", 'visitor@example.com')->getStatusCode(), "Registration $i");
    }
  }

  /**
   * The IP limit, when turned on, only counts a trusted client address.
   */
  public function testIpLimitOnlyForTrustedAddress(): void {
    $this->setSetting('reverse_proxy', TRUE);
    $this->setSetting('reverse_proxy_addresses', ['10.0.0.1']);
    $this->setSetting('vactory_decoupled_user_flood', [
      'password_reset' => ['ip_limit' => 2, 'ip_window' => 120],
      'server_addresses' => ['10.0.0.9', '198.18.0.0/15'],
    ]);
    $front_direct = ['REMOTE_ADDR' => '10.0.0.9'];
    $front_proxied = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '10.0.0.9'];
    $other_direct = ['REMOTE_ADDR' => '198.51.100.7'];
    $front_range = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.19.4.2'];
    $visitor = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.5'];
    foreach ([$front_direct, $front_proxied, $other_direct, $front_range] as $n => $server) {
      for ($i = 1; $i <= 3; $i++) {
        $response = $this->postReset("user$n-$i@example.com", $server);
        $this->assertSame(202, $response->getStatusCode(), "Untrusted address $n, request $i");
      }
    }
    $this->assertSame(202, $this->postReset('a@example.com', $visitor)->getStatusCode());
    $this->assertSame(202, $this->postReset('b@example.com', $visitor)->getStatusCode());
    $this->assertTooManyRequests($this->postReset('c@example.com', $visitor), 120);
  }

  /**
   * Without reverse proxy, the IP limit never applies.
   */
  public function testIpLimitWithoutReverseProxy(): void {
    $this->setSetting('vactory_decoupled_user_flood', [
      'password_reset' => ['ip_limit' => 1],
    ]);
    for ($i = 1; $i <= 3; $i++) {
      $response = $this->postReset("user$i@example.com", ['HTTP_X_FORWARDED_FOR' => '203.0.113.5']);
      $this->assertSame(202, $response->getStatusCode(), "Request $i");
    }
  }

  /**
   * Asserts a JSON:API 429 response with its Retry-After header.
   */
  protected function assertTooManyRequests(Response $response, int $retry_after): void {
    $body = (string) $response->getContent();
    $this->assertSame(429, $response->getStatusCode(), $body);
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $this->assertSame((string) $retry_after, $response->headers->get('Retry-After'));
    $error = Json::decode($body)['errors'][0];
    $this->assertSame('429', $error['status']);
    $this->assertSame('Too Many Requests', $error['title']);
    $this->assertSame('Too many requests. Try again later.', $error['detail']);
  }

  /**
   * Returns a response document without its jsonapi member.
   */
  protected function body(Response $response): array {
    $document = Json::decode((string) $response->getContent());
    unset($document['jsonapi']);
    return $document;
  }

  /**
   * Posts a password reset request.
   */
  protected function postReset(string $mail, array $server = []): Response {
    return $this->post('/api/user/password/reset', [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => ['mail' => $mail],
      ],
    ], $server);
  }

  /**
   * Posts a password reset request by account name.
   */
  protected function postResetByName(string $name): Response {
    return $this->post('/api/user/password/reset', [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => ['name' => $name],
      ],
    ]);
  }

  /**
   * Returns the id of the member account.
   */
  protected function memberId(): string {
    $accounts = $this->container->get('entity_type.manager')->getStorage('user')->loadByProperties(['name' => 'member']);
    return (string) reset($accounts)->id();
  }

  /**
   * Posts a registration request.
   */
  protected function postRegistration(string $name, string $mail, array $server = []): Response {
    return $this->post('/api/user/register', [
      'data' => [
        'type' => 'user--user',
        'attributes' => [
          'name' => $name,
          'mail' => $mail,
          'pass' => 'Visitor-secret-1',
        ],
      ],
    ], $server);
  }

  /**
   * Posts a JSON:API document as an anonymous visitor.
   */
  protected function post(string $path, array $document, array $server = []): Response {
    $request = Request::create($path, 'POST', [], [], [], $server + [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], Json::encode($document));
    return $this->container->get('http_kernel')->handle($request);
  }

}
