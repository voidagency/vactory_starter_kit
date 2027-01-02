<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The deprecated sendOtpByMail() sends a clean mail with the shipped body.
 *
 * The shipped default body holds the code token. The deprecated method must
 * replace it, as sendMailOtp() does, so that the raw token is not shown in
 * the mail (Redmine #73622).
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpLegacyMailTest extends KernelTestBase {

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
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'filter', 'vactory_otp']);
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
  }

  /**
   * The deprecated sendOtpByMail() with the shipped body does not show "!otp".
   */
  public function testLegacyMailHasNoLiteralToken(): void {
    // The test checks the deprecated method on purpose.
    // @phpstan-ignore method.deprecated
    $otp = \Drupal::service('vactory_otp.send_otp')->sendOtpByMail('Test OTP', 'dest@example.com');
    $this->assertNotEmpty($otp);
    $mails = $this->getMails();
    $this->assertCount(1, $mails);
    $mail = end($mails);
    $this->assertStringNotContainsString('!otp', (string) $mail['body'], 'The mail does not show the raw token.');
    $this->assertStringContainsString((string) $otp, (string) $mail['body'], 'The mail contains the code.');
  }

}
