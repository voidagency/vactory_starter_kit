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
 * A code asked through the route is mailed with the shipped templates.
 *
 * On a site that never set the message templates, the mail of the code went
 * without a subject and without the code (Redmine #73622). The site only
 * chooses the login field and the channel; the templates are the shipped
 * ones.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpMailDefaultsTest extends KernelTestBase {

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
   * The mail of a code has a subject and the code, from the shipped config.
   */
  public function testMailHasSubjectAndCode(): void {
    // What the site chooses: the login field and the channel. The message
    // templates are left as shipped.
    $this->config('vactory_otp.login_settings')
      ->set('login_field', 'mail')
      ->set('email_field', 'mail')
      ->set('canal', 'email')
      ->save();
    $account = User::create(['name' => 'otp', 'mail' => 'otp@example.com', 'status' => 1]);
    $account->save();

    $generated = $this->request(Request::create('/api/otp/generate/otp@example.com?_format=json'));
    $this->assertSame(200, $generated['status'], json_encode($generated['body']));

    $mails = $this->getMails();
    $this->assertCount(1, $mails, 'The code is sent.');
    $mail = end($mails);
    $this->assertNotEmpty($mail['subject'], 'The mail has a subject.');

    // The code of the mail is the code stored on the account: it is in the
    // subject and in the body (the ticket asks for both).
    $account = User::load($account->id());
    $stored = json_decode((string) $account->get('otp')->value, TRUE);
    $this->assertIsArray($stored);
    $this->assertStringContainsString((string) $stored['otp'], (string) $mail['subject'], 'The mail subject contains the code.');
    $this->assertStringContainsString((string) $stored['otp'], (string) $mail['body'], 'The mail body contains the code.');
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
