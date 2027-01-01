<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook sets the default mail subject, body and cooldown.
 *
 * On a site that never saved the OTP settings, the mail of a code went
 * without a subject and without the code, and no delay was kept between two
 * codes. The update fills them only where they are empty; values set by the
 * site are kept (Redmine #73622).
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpMailDefaultsUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'vactory_sms_sender',
    'vactory_otp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_handler')->loadInclude('vactory_otp', 'install');
  }

  /**
   * The shipped config gives a subject, a body with the code, a cooldown.
   */
  public function testShippedConfig(): void {
    $shipped = (new FileStorage(dirname(__DIR__, 3) . '/config/install'))->read('vactory_otp.settings');
    $this->assertIsArray($shipped);
    $this->assertNotEmpty($shipped['default_mail_subject'], 'The shipped mail subject is not empty.');
    $this->assertStringContainsString('!otp', (string) $shipped['default_mail_subject'], 'The shipped mail subject holds the code token.');
    $this->assertIsArray($shipped['default_mail_body']);
    $this->assertStringContainsString('!otp', (string) $shipped['default_mail_body']['value'], 'The shipped mail body holds the code token.');
    $this->assertGreaterThan(0, (int) $shipped['cooldown'], 'The shipped cooldown is positive.');

    // Installed as shipped, under the schema check.
    $this->installConfig(['vactory_otp']);
    $config = $this->config('vactory_otp.settings');
    $this->assertSame($shipped['default_mail_subject'], $config->get('default_mail_subject'));
    $this->assertSame($shipped['default_mail_body'], $config->get('default_mail_body'));
    $this->assertSame($shipped['cooldown'], $config->get('cooldown'));
  }

  /**
   * An empty subject, an empty body and an empty cooldown are set.
   */
  public function testEmptyValuesAreSet(): void {
    $this->writeSettings([
      'from' => 'Site',
      'url' => 'https://sms.example.com/send',
      'api_key' => '',
      'cooldown' => '',
      'default_sms_body' => '',
      'default_mail_subject' => '',
      'default_mail_body' => '',
    ]);
    vactory_otp_update_10003();
    $settings = $this->readSettings();
    $this->assertNotEmpty($settings['default_mail_subject']);
    $this->assertIsArray($settings['default_mail_body']);
    $this->assertStringContainsString('!otp', $settings['default_mail_body']['value']);
    $this->assertGreaterThan(0, (int) $settings['cooldown']);
    // The other keys are kept.
    $this->assertSame('Site', $settings['from']);
    $this->assertSame('https://sms.example.com/send', $settings['url']);
    $this->assertSame('', $settings['api_key']);
    $this->assertSame('', $settings['default_sms_body']);
  }

  /**
   * The keys are absent (the settings form was never saved).
   */
  public function testMissingValuesAreSet(): void {
    $this->writeSettings(['from' => 'Site']);
    vactory_otp_update_10003();
    $settings = $this->readSettings();
    $this->assertNotEmpty($settings['default_mail_subject']);
    $this->assertIsArray($settings['default_mail_body']);
    $this->assertStringContainsString('!otp', $settings['default_mail_body']['value']);
    $this->assertGreaterThan(0, (int) $settings['cooldown']);
    $this->assertSame('Site', $settings['from']);
  }

  /**
   * The old empty string form of the body is replaced by the new form.
   */
  public function testOldEmptyBodyFormReplaced(): void {
    $this->writeSettings([
      'default_mail_subject' => '',
      'default_mail_body' => '',
      'cooldown' => 0,
    ]);
    vactory_otp_update_10003();
    $settings = $this->readSettings();
    // The form and the mail template read a formatted text (body.text.value).
    $this->assertIsArray($settings['default_mail_body']);
    $this->assertArrayHasKey('format', $settings['default_mail_body']);
    $this->assertStringContainsString('!otp', $settings['default_mail_body']['value']);
  }

  /**
   * Values set by the site are not changed.
   */
  public function testSetValuesAreKept(): void {
    $this->writeSettings([
      'cooldown' => 120,
      'default_mail_subject' => 'Mon code',
      'default_mail_body' => ['value' => 'Votre code : !otp', 'format' => 'plain_text'],
    ]);
    vactory_otp_update_10003();
    $this->assertSame([
      'cooldown' => 120,
      'default_mail_subject' => 'Mon code',
      'default_mail_body' => ['value' => 'Votre code : !otp', 'format' => 'plain_text'],
    ], $this->readSettings());
  }

  /**
   * A cooldown of 0, set by the site to keep no delay, is not changed.
   */
  public function testZeroCooldownIsKept(): void {
    foreach ([0, '0'] as $cooldown) {
      $this->writeSettings(['from' => 'Site', 'cooldown' => $cooldown]);
      vactory_otp_update_10003();
      $settings = $this->readSettings();
      $this->assertEquals(0, $settings['cooldown']);
      $this->assertNotEmpty($settings['default_mail_subject'], 'The empty subject is still set.');
    }
  }

  /**
   * A body set by the site, in the old string form, is not changed either.
   */
  public function testSetOldFormBodyIsKept(): void {
    $this->writeSettings([
      'default_mail_subject' => 'Mon code',
      'default_mail_body' => 'Votre code : [site:short-name]',
      'cooldown' => 90,
    ]);
    vactory_otp_update_10003();
    $this->assertSame('Votre code : [site:short-name]', $this->readSettings()['default_mail_body']);
  }

  /**
   * Writes the settings to the storage, as an older site has them.
   */
  private function writeSettings(array $data): void {
    $this->container->get('config.storage')->write('vactory_otp.settings', $data);
    $this->container->get('config.factory')->reset();
  }

  /**
   * The stored settings.
   */
  private function readSettings(): array {
    return $this->container->get('config.storage')->read('vactory_otp.settings');
  }

}
