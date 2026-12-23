<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_otp\Form\VactoryOtpConfigForm;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The API key of vactory_otp comes from settings.php first.
 *
 * The SMS sender read vactory_otp.settings:api_key through getEditable(),
 * which ignores settings.php: the key had to be stored in the config,
 * exported with the site, and the settings form showed it in clear. The key
 * of settings.php now comes first; a key stored in the config is still read,
 * deprecated.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class ApiKeySettingsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'vactory_sms_sender',
    'vactory_otp',
  ];

  /**
   * {@inheritdoc}
   *
   * The form saves cooldown and default_mail_subject, which have no schema on
   * 3.x (Redmine #73165).
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Requests sent to the SMS API.
   */
  private array $requests = [];

  /**
   * Deprecation messages raised during the test.
   */
  private array $deprecations = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'filter']);
    $this->storeKey('in-config');
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 5, new Response(200, [], '{}'))));
    $stack->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['vactory_otp.settings']);
    parent::tearDown();
  }

  /**
   * Stores the config, as the settings form did.
   */
  private function storeKey(string $key): void {
    $this->container->get('config.storage')->write('vactory_otp.settings', [
      'url' => 'https://sms.example.com/send',
      'api_key' => $key,
      'from' => 'Site',
      'default_sms_body' => 'Code',
    ]);
    $this->container->get('config.factory')->reset();
  }

  /**
   * Sets the key as settings.php does.
   */
  private function setSettingsKey(string $key): void {
    $GLOBALS['config']['vactory_otp.settings']['api_key'] = $key;
    $this->container->get('config.factory')->reset();
  }

  /**
   * Runs a callable, keeps the deprecations about the API key.
   */
  private function collectDeprecations(callable $callable): mixed {
    $this->deprecations = [];
    set_error_handler(function (int $level, string $message): bool {
      if (str_contains($message, 'API key of vactory_otp')) {
        $this->deprecations[] = $message;
      }
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      return $callable();
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * Sends an SMS through the service, returns its Authorization header.
   */
  private function sendSms(): string {
    $this->collectDeprecations(fn () => $this->container->get('vactory_otp.send_otp')->sendOtpBySms('+10000000000', 'Code', '12345'));
    $this->assertCount(1, $this->requests);
    return $this->requests[0]['request']->getHeaderLine('Authorization');
  }

  /**
   * The key of settings.php is sent, even with one in the config.
   */
  public function testSettingsKeySent(): void {
    $this->setSettingsKey('in-settings');
    $this->assertSame('App in-settings', $this->sendSms());
    $this->assertSame([], $this->deprecations);
  }

  /**
   * A key stored in the config is still sent, deprecated.
   */
  public function testStoredKeyDeprecated(): void {
    $this->assertSame('App in-config', $this->sendSms());
    $this->assertCount(1, $this->deprecations);
    $this->assertStringContainsString('is deprecated in vactory_starter_kit:3.4.2', $this->deprecations[0]);
  }

  /**
   * The settings form never shows the key.
   */
  public function testFormDoesNotShowKey(): void {
    $form = $this->container->get('form_builder')->getForm(VactoryOtpConfigForm::class);
    $this->assertSame('password', $form['otp_api_key']['#type']);
    $this->assertStringNotContainsString('in-config', json_encode($form['otp_api_key']));

    $this->setSettingsKey('in-settings');
    $form = $this->container->get('form_builder')->getForm(VactoryOtpConfigForm::class);
    $this->assertSame('item', $form['otp_api_key']['#type']);
    $this->assertStringNotContainsString('in-', json_encode($form['otp_api_key']));
  }

  /**
   * With settings.php, saving the form removes the key from the config.
   */
  public function testFormRemovesStoredKeyWhenSettingsGiveIt(): void {
    $this->setSettingsKey('in-settings');
    $this->submitForm(['otp_api_key' => 'typed']);
    $this->assertSame('', $this->container->get('config.storage')->read('vactory_otp.settings')['api_key']);
  }

  /**
   * Without settings.php: a blank field keeps the key, a new one is signaled.
   */
  public function testFormKeepsOrSignalsStoredKey(): void {
    $this->submitForm(['otp_api_key' => '']);
    $this->assertSame('in-config', $this->container->get('config.storage')->read('vactory_otp.settings')['api_key']);
    $this->assertSame([], $this->deprecations);

    $this->submitForm(['otp_api_key' => 'typed']);
    $this->assertSame('typed', $this->container->get('config.storage')->read('vactory_otp.settings')['api_key']);
    $this->assertCount(1, $this->deprecations);
  }

  /**
   * Submits the settings form.
   */
  private function submitForm(array $values): void {
    $form_state = (new FormState())->setValues($values + [
      'url' => 'https://sms.example.com/send',
      'from' => 'Site',
      'cooldown' => 60,
      'default_sms_body' => 'Code',
      'default_mail_subject' => 'Code',
      'default_mail_body' => ['value' => 'Code: !otp', 'format' => 'plain_text'],
    ]);
    $this->collectDeprecations(fn () => $this->container->get('form_builder')->submitForm(VactoryOtpConfigForm::class, $form_state));
    $this->assertSame([], $form_state->getErrors());
    $this->container->get('config.factory')->reset();
  }

}
