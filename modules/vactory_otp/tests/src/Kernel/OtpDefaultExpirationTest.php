<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * OTP login with the config installed by the module (Redmine #73621).
 *
 * The validity of a code is not set by the site: the installed value is used.
 * Without it, every code was expired as soon as it was sent.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpDefaultExpirationTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'serialization',
    'vactory_sms_sender',
    'vactory_otp',
  ];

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
    $this->installConfig(['system', 'user', 'filter', 'vactory_otp']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
  }

  /**
   * A code asked through the route opens the session, without a set validity.
   */
  public function testCodeAcceptedWithInstalledConfig(): void {
    // What the site chooses (no default): the login field and the channel.
    // The validity is left as installed.
    $this->config('vactory_otp.login_settings')
      ->set('login_field', 'mail')
      ->set('email_field', 'mail')
      ->set('canal', 'email')
      ->save();
    $this->config('vactory_otp.settings')
      ->set('default_mail_body', ['value' => 'Code: !otp', 'format' => 'plain_text'])
      ->set('default_mail_subject', 'Code')
      ->save();
    $account = User::create(['name' => 'otp', 'mail' => 'otp@example.com', 'status' => 1]);
    $account->save();

    $generated = $this->request(Request::create('/api/otp/generate/otp@example.com?_format=json'));
    $this->assertSame(200, $generated['status']);
    $mails = $this->getMails();
    $this->assertCount(1, $mails, 'The code is sent.');
    $this->assertSame(1, preg_match('/Code: (\d{5})/', (string) end($mails)['body'], $match));

    $validated = $this->request(Request::create('/api/otp/validate?_format=json', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode([
      'uid' => $generated['body']['uid'],
      'otp' => $match[1],
    ])));
    $this->assertSame(200, $validated['status'], json_encode($validated['body']));
    $this->assertSame((int) $account->id(), $validated['body']['uid']);
    $this->assertSame(300, $this->config('vactory_otp.login_settings')->get('expiration'), 'The installed validity.');
  }

  /**
   * Handles a request, as the front sends it.
   */
  private function request(Request $request): array {
    $response = $this->container->get('http_kernel')->handle($request);
    return [
      'status' => $response->getStatusCode(),
      'body' => (array) json_decode((string) $response->getContent(), TRUE),
    ];
  }

}
