<?php

namespace Drupal\Tests\vactory_otp\Kernel;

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
 * Code check of POST /api/otp/validate, through the routes of the module.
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
    $this->assertSame(['timestamp', 'hash'], array_keys($valid['body']));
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
      'true' => [TRUE],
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
   * The stored code is not readable, even by its account.
   */
  public function testStoredCodeNotReadable(): void {
    $this->generate();
    $account = User::load($this->account->id());
    $this->assertFalse($account->get('otp')->access('view', $account));
    $this->assertFalse($account->get('otp')->access('edit', $account));
  }

  /**
   * Asks a code through the route and returns the code of the mail.
   */
  private function generate(): string {
    $response = $this->container->get('http_kernel')->handle(Request::create('/api/otp/generate/otp@example.com?_format=json'));
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $mails = $this->getMails();
    $this->assertMatchesRegularExpression('/Code: (\d{5})/', (string) end($mails)['body']);
    preg_match('/Code: (\d{5})/', (string) end($mails)['body'], $match);
    return $match[1];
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
