<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Lock\DatabaseLockBackend;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_core\CoreCompat;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Codes asked by /api/otp/generate and checked by /api/otp/validate.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpValidateTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'serialization',
    'vactory_sms_sender',
    'vactory_otp',
  ];

  /**
   * The account the codes are asked for.
   */
  private UserInterface $account;

  /**
   * The "uid" given by the last call to /api/otp/generate.
   */
  private string $handle = '';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Only Drupal\vactory_core\CoreCompat is needed, not the vactory_core
    // module and its dependencies.
    $modules = dirname($this->container->get('extension.list.module')->getPath('vactory_otp'));
    $this->container->get('class_loader')->addPsr4('Drupal\\vactory_core\\', $this->root . '/' . $modules . '/vactory_core/src');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    // Written to the storage: vactory_otp.login_settings, cooldown and
    // default_mail_subject have no schema (not shipped config).
    $this->container->get('config.storage')->write('vactory_otp.login_settings', [
      'login_field' => 'mail',
      'email_field' => 'mail',
      'canal' => 'email',
      'expiration' => 300,
    ]);
    $this->container->get('config.storage')->write('vactory_otp.settings', [
      'default_mail_body' => ['value' => 'Code: !otp', 'format' => 'plain_text'],
      'default_mail_subject' => 'Code',
    ]);
    $this->container->get('config.factory')->reset();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['name' => 'admin', 'mail' => 'admin@example.com', 'status' => 1])->save();
    $this->account = User::create(['name' => 'otp', 'mail' => 'otp@example.com', 'status' => 1]);
    $this->account->save();
  }

  /**
   * The code received gives a one-time login link, once.
   */
  public function testCodeGivesOneTimeLinkOnce(): void {
    $code = $this->generate();
    $wrong = $this->validate(['uid' => $this->uid(), 'otp' => $code === '11111' ? '22222' : '11111']);
    $this->assertSame(400, $wrong['status']);
    $this->assertArrayNotHasKey('hash', $wrong['body']);

    $valid = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(200, $valid['status']);
    $this->assertSame(['uid', 'timestamp', 'hash'], array_keys($valid['body']));
    $this->assertSame((int) $this->account->id(), $valid['body']['uid']);
    $account = User::load($this->account->id());
    $this->assertTrue(hash_equals(CoreCompat::userPassRehash($account, $valid['body']['timestamp']), $valid['body']['hash']));

    $again = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(400, $again['status'], 'A code is used once.');
    $this->assertArrayNotHasKey('hash', $again['body']);
  }

  /**
   * A code that is not a string of digits is refused.
   */
  #[DataProvider('providerNonStringCodes')]
  public function testNonStringCodeRefused(mixed $otp): void {
    $this->generate();
    $response = $this->validate(['uid' => $this->uid(), 'otp' => $otp]);
    $this->assertSame(400, $response['status']);
    $this->assertArrayNotHasKey('hash', $response['body']);
  }

  /**
   * Codes of other types, or empty.
   */
  public static function providerNonStringCodes(): array {
    return [
      'boolean value' => [TRUE],
      'array' => [['0']],
      'zero' => [0],
      'empty string' => [''],
      'float' => [1.0],
    ];
  }

  /**
   * Malformed requests are refused without error.
   */
  public function testMalformedRequestRefused(): void {
    $code = $this->generate();
    foreach ([['uid' => [$this->uid()], 'otp' => $code], ['uid' => 'x', 'otp' => $code], ['otp' => $code], 'null'] as $body) {
      $response = $this->validate($body);
      $this->assertSame(400, $response['status'], json_encode($body));
      $this->assertArrayNotHasKey('hash', $response['body']);
    }
  }

  /**
   * An expired code is refused.
   */
  public function testExpiredCodeRefused(): void {
    $code = $this->generate();
    $this->account = User::load($this->account->id());
    $stored = json_decode($this->account->get('otp')->value, TRUE);
    $stored['timestamp'] -= 301;
    $this->account->set('otp', json_encode($stored))->save();
    $this->assertSame(400, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);
  }

  /**
   * After too many wrong codes, the right one is refused too.
   */
  public function testAttemptsLimited(): void {
    $code = $this->generate();
    $other = $code === '11111' ? '22222' : '11111';
    for ($i = 0; $i < 5; $i++) {
      $this->assertSame(400, $this->validate(['uid' => $this->uid(), 'otp' => $other])['status']);
    }
    $response = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(429, $response['status']);
    $this->assertArrayNotHasKey('hash', $response['body']);
  }

  /**
   * After too many wrong codes, a new code opens the session.
   */
  public function testNewCodeAfterTooManyAttempts(): void {
    $code = $this->generate();
    $other = $code === '11111' ? '22222' : '11111';
    for ($i = 0; $i < 5; $i++) {
      $this->assertSame(400, $this->validate(['uid' => $this->uid(), 'otp' => $other])['status']);
    }
    $this->assertSame(429, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);

    $code = $this->generate();
    $response = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(200, $response['status'], json_encode($response['body']));
    $this->assertSame((int) $this->account->id(), $response['body']['uid']);
  }

  /**
   * After a 429, a code asked at once is sent and accepted.
   */
  public function testCodeSentAtOnceAfterTooManyAttempts(): void {
    $this->setCooldown(60);
    $code = $this->generate();
    $other = $code === '11111' ? '22222' : '11111';
    for ($i = 0; $i < 5; $i++) {
      $this->validate(['uid' => $this->uid(), 'otp' => $other]);
    }
    $this->assertSame(429, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);

    $this->assertCount(1, $this->getMails());
    $code = $this->generate();
    $this->assertCount(2, $this->getMails(), 'The new code is sent.');
    $this->assertSame(200, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);
  }

  /**
   * After a login, a code asked at once is sent.
   */
  public function testCodeSentAtOnceAfterLogin(): void {
    $this->setCooldown(60);
    $code = $this->generate();
    $this->assertSame(200, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);

    $code = $this->generate();
    $this->assertCount(2, $this->getMails(), 'The new code is sent.');
    $this->assertSame(200, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);
  }

  /**
   * While a code is valid, a second code is not sent before the cooldown.
   */
  public function testCooldownBetweenValidCodes(): void {
    $this->setCooldown(60);
    $code = $this->generate();
    $response = $this->get('/api/otp/generate/otp@example.com');
    $this->assertSame(200, $response['status']);
    $this->assertCount(1, $this->getMails(), 'No second code during the cooldown.');
    $this->assertSame(200, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);
  }

  /**
   * While another validation for the account runs, the code is refused.
   */
  public function testConcurrentValidationIsRefused(): void {
    $code = $this->generate();
    // Locks of a site (the test kernel has none), and another request that
    // holds the lock of this account.
    $this->container->set('lock', new DatabaseLockBackend($this->container->get('database')));
    $other_request = new DatabaseLockBackend($this->container->get('database'));
    $this->assertTrue($other_request->acquire('vactory_otp.validate:' . $this->uid()));
    $response = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(400, $response['status']);
    $this->assertArrayNotHasKey('hash', $response['body']);
    $other_request->release('vactory_otp.validate:' . $this->uid());
    $this->assertSame(200, $this->validate(['uid' => $this->uid(), 'otp' => $code])['status']);
  }

  /**
   * The stored code is not readable, even by its account.
   */
  public function testStoredCodeNotReadable(): void {
    $this->generate();
    $account = User::load($this->account->id());
    $this->assertFalse($account->get('otp')->access('view', $account));
    $this->assertFalse($account->get('otp')->access('edit', $account));
  }

  /**
   * The "uid" given by generate is checked with the code, as the front does.
   */
  public function testHandleFromGenerate(): void {
    $code = $this->generate();
    $this->assertNotSame($this->uid(), $this->handle, 'generate does not give the account id.');
    $valid = $this->validate(['uid' => $this->handle, 'otp' => $code]);
    $this->assertSame(200, $valid['status']);
    $this->assertSame((int) $this->account->id(), $valid['body']['uid']);
    $account = User::load($this->account->id());
    $this->assertTrue(hash_equals(CoreCompat::userPassRehash($account, $valid['body']['timestamp']), $valid['body']['hash']));
    $this->assertSame(400, $this->validate(['uid' => str_repeat('a', 32), 'otp' => $code])['status']);
  }

  /**
   * Generate answers the same, whether an account matches or not.
   */
  public function testGenerateSameResponseForAnyValue(): void {
    User::create(['name' => 'blocked', 'mail' => 'blocked@example.com', 'status' => 0])->save();
    $responses = [];
    foreach (['otp@example.com', 'nobody@example.com', 'blocked@example.com'] as $value) {
      $response = $this->get('/api/otp/generate/' . $value);
      $responses[$value] = [$response['status'], array_keys($response['body'])];
      $this->assertArrayNotHasKey('error_message', $response['body'], $value);
      $this->assertNotSame($this->uid(), (string) ($response['body']['uid'] ?? ''), $value);
    }
    $this->assertSame([200, ['uid']], $responses['otp@example.com']);
    $this->assertSame($responses['otp@example.com'], $responses['nobody@example.com']);
    $this->assertSame($responses['otp@example.com'], $responses['blocked@example.com']);
    $this->assertCount(1, $this->getMails(), 'Only the active account gets a code.');
  }

  /**
   * During the cooldown, the request handle of a second request is accepted.
   */
  public function testHandleOfRequestDuringCooldown(): void {
    $this->setCooldown(60);
    $code = $this->generate();
    $first = $this->handle;
    $second = $this->get('/api/otp/generate/otp@example.com');
    $this->assertSame(200, $second['status']);
    $this->assertCount(1, $this->getMails(), 'No second code during the cooldown.');
    $handle = (string) ($second['body']['uid'] ?? '');
    $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $handle);
    $this->assertNotSame($first, $handle);

    $valid = $this->validate(['uid' => $handle, 'otp' => $code]);
    $this->assertSame(200, $valid['status'], json_encode($valid['body']));
    $this->assertSame((int) $this->account->id(), $valid['body']['uid']);
    // The code is used: no handle of this code is accepted any more.
    $this->assertSame(400, $this->validate(['uid' => $first, 'otp' => $code])['status']);
  }

  /**
   * The account id is still accepted as "uid", during the cooldown too.
   */
  public function testAccountIdAcceptedDuringCooldown(): void {
    $this->setCooldown(60);
    $code = $this->generate();
    $this->assertSame(200, $this->get('/api/otp/generate/otp@example.com')['status']);
    $valid = $this->validate(['uid' => $this->uid(), 'otp' => $code]);
    $this->assertSame(200, $valid['status'], json_encode($valid['body']));
    $this->assertSame((int) $this->account->id(), $valid['body']['uid']);
  }

  /**
   * During the cooldown, the response has the same form for any value.
   */
  public function testRequestDuringCooldownSameResponseForAnyValue(): void {
    $this->setCooldown(60);
    $handles = [];
    foreach (['otp@example.com', 'nobody@example.com'] as $value) {
      for ($i = 0; $i < 2; $i++) {
        $response = $this->get('/api/otp/generate/' . $value);
        $this->assertSame(200, $response['status'], $value);
        $this->assertSame(['uid'], array_keys($response['body']), $value);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', (string) $response['body']['uid'], $value);
        $handles[] = $response['body']['uid'];
      }
    }
    $this->assertCount(4, array_unique($handles), 'A new handle for each request.');
  }

  /**
   * Codes asked for a login value are limited.
   */
  public function testGenerateLimitedPerValue(): void {
    for ($i = 0; $i < 5; $i++) {
      $this->assertSame(200, $this->get('/api/otp/generate/otp@example.com')['status']);
    }
    $response = $this->get('/api/otp/generate/otp@example.com');
    $this->assertSame(429, $response['status']);
    $this->assertCount(5, $this->getMails());
  }

  /**
   * Codes asked from an IP address are limited, whatever the value.
   */
  public function testGenerateLimitedPerIp(): void {
    for ($i = 0; $i < 20; $i++) {
      $this->assertSame(200, $this->get('/api/otp/generate/nobody' . $i . '@example.com')['status']);
    }
    $this->assertSame(429, $this->get('/api/otp/generate/otp@example.com')['status']);
    $this->assertCount(0, $this->getMails());
  }

  /**
   * Codes are drawn with random_int().
   */
  public function testCodesUseRandomInt(): void {
    $source = file_get_contents($this->root . '/' . $this->container->get('extension.list.module')->getPath('vactory_otp') . '/src/Services/VactoryOtpService.php');
    $this->assertDoesNotMatchRegularExpression('/(?<![\w>:])(mt_)?rand\s*\(/', $source);
    $this->assertStringContainsString('random_int(', $source);
  }

  /**
   * Sets the delay between two codes of an account, in seconds.
   */
  private function setCooldown(int $seconds): void {
    $storage = $this->container->get('config.storage');
    $settings = $storage->read('vactory_otp.settings');
    $settings['cooldown'] = $seconds;
    $storage->write('vactory_otp.settings', $settings);
    $this->container->get('config.factory')->reset();
  }

  /**
   * Asks a code through the route and returns the code of the mail.
   */
  private function generate(): string {
    $response = $this->get('/api/otp/generate/otp@example.com');
    $this->assertSame(200, $response['status'], json_encode($response['body']));
    $this->handle = (string) ($response['body']['uid'] ?? '');
    $mails = $this->getMails();
    $this->assertMatchesRegularExpression('/Code: (\d{5})/', (string) end($mails)['body']);
    preg_match('/Code: (\d{5})/', (string) end($mails)['body'], $match);
    return $match[1];
  }

  /**
   * Gets a path of the module, as the front does.
   */
  private function get(string $path): array {
    $response = $this->container->get('http_kernel')->handle(Request::create($path . '?_format=json'));
    return [
      'status' => $response->getStatusCode(),
      'body' => (array) json_decode((string) $response->getContent(), TRUE),
    ];
  }

  /**
   * Posts a body to /api/otp/validate, as the front does.
   */
  private function validate(mixed $body): array {
    $request = Request::create('/api/otp/validate?_format=json', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], is_string($body) ? $body : json_encode($body));
    $response = $this->container->get('http_kernel')->handle($request);
    return [
      'status' => $response->getStatusCode(),
      'body' => (array) json_decode((string) $response->getContent(), TRUE),
    ];
  }

  /**
   * The uid, as the front sends it.
   */
  private function uid(): string {
    return (string) $this->account->id();
  }

}
