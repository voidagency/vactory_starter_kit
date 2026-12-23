<?php

namespace Drupal\Tests\vactory_sms_sender\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;
use Drupal\vactory_sms_sender\Plugin\Form\VactorySmsSenderSettings;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The secrets of vactory_sms_sender come from settings.php first.
 *
 * The settings form sent the API token back to the browser and kept both
 * secrets in the config, exported with the site; its preset buttons wrote
 * example credentials. The secrets of settings.php now come first; a secret
 * stored in the config is still read, deprecated.
 *
 * @group vactory_sms_sender
 */
#[RunTestsInSeparateProcesses]
class SecretSettingsTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_sms_sender'];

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
    $this->storeSettings('api_key', 'token-in-config', '');
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 5, new Response(200, [], '{}'))));
    $stack->push(Middleware::history($this->requests));
    $this->container->set('http_client', new Client(['handler' => $stack]));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['vactory_sms_sender.settings']);
    parent::tearDown();
  }

  /**
   * Stores the config, as the settings form did.
   */
  private function storeSettings(string $authorization, string $token, string $password): void {
    $this->container->get('config.storage')->write('vactory_sms_sender.settings', [
      'endpoint' => 'https://sms.example.com/send',
      'from' => 'Site',
      'authorization' => $authorization,
      'api_access_token' => $token,
      'api_key_add_to' => $authorization === 'api_key' ? 'header' : '',
      'api_key_query_param_name' => '',
      'api_key_header_prefix' => $authorization === 'api_key' ? 'App' : '',
      'basic_auth_username' => $authorization === 'basic' ? 'user' : '',
      'basic_auth_password' => $password,
      'api_content_type' => 'json',
      'data_keys' => [
        'sms_from_key' => 'from',
        'sms_to_key' => 'to',
        'sms_body_key' => 'text',
      ],
    ]);
    $this->container->get('config.factory')->reset();
  }

  /**
   * Sets a secret as settings.php does.
   */
  private function setSettingsSecret(string $key, string $value): void {
    $GLOBALS['config']['vactory_sms_sender.settings'][$key] = $value;
    $this->container->get('config.factory')->reset();
  }

  /**
   * Runs a callable, keeps the deprecations about the secrets.
   */
  private function collectDeprecations(callable $callable): mixed {
    $this->deprecations = [];
    set_error_handler(function (int $level, string $message): bool {
      if (str_contains($message, 'of vactory_sms_sender')) {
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
    $sent = $this->collectDeprecations(fn () => $this->container->get('vactory_sms_sender.manager')->sendSms('+10000000000', 'Hello'));
    $this->assertTrue($sent);
    $this->assertCount(1, $this->requests);
    return $this->requests[0]['request']->getHeaderLine('Authorization');
  }

  /**
   * The token of settings.php is sent, even with one in the config.
   */
  public function testSettingsTokenSent(): void {
    $this->setSettingsSecret('api_access_token', 'token-in-settings');
    $this->assertSame('App token-in-settings', $this->sendSms());
    $this->assertSame([], $this->deprecations);
  }

  /**
   * A token stored in the config is still sent, deprecated.
   */
  public function testStoredTokenDeprecated(): void {
    $this->assertSame('App token-in-config', $this->sendSms());
    $this->assertCount(1, $this->deprecations);
    $this->assertStringContainsString('api_access_token of vactory_sms_sender', $this->deprecations[0]);
    $this->assertStringContainsString('is deprecated in vactory_starter_kit:3.4.2', $this->deprecations[0]);
  }

  /**
   * A basic auth password stored in the config is still sent, deprecated.
   */
  public function testStoredPasswordDeprecated(): void {
    $this->storeSettings('basic', '', 'pass-in-config');
    $this->assertSame('Basic ' . base64_encode('user:pass-in-config'), $this->sendSms());
    $this->assertCount(1, $this->deprecations);
    $this->assertStringContainsString('basic_auth_password of vactory_sms_sender', $this->deprecations[0]);
  }

  /**
   * The settings form never shows the secrets.
   */
  public function testFormDoesNotShowSecrets(): void {
    $this->storeSettings('api_key', 'token-in-config', 'pass-in-config');
    $form = $this->container->get('form_builder')->getForm(VactorySmsSenderSettings::class);
    foreach (['api_access_token', 'basic_auth_password'] as $key) {
      $element = $form['authorization_settings'][$key];
      $this->assertSame('password', $element['#type'], $key);
      $this->assertSame('new-password', $element['#attributes']['autocomplete'], $key);
      $this->assertStringNotContainsString('-in-config', json_encode($element), $key);
    }

    $this->setSettingsSecret('api_access_token', 'token-in-settings');
    $this->setSettingsSecret('basic_auth_password', 'pass-in-settings');
    $form = $this->container->get('form_builder')->getForm(VactorySmsSenderSettings::class);
    foreach (['api_access_token', 'basic_auth_password'] as $key) {
      $element = $form['authorization_settings'][$key];
      $this->assertSame('item', $element['#type'], $key);
      $this->assertStringNotContainsString('-in-', json_encode($element), $key);
    }
  }

  /**
   * Without settings.php: a blank field keeps the secret, a new one is saved.
   */
  public function testFormKeepsOrSignalsStoredSecret(): void {
    $this->submitForm(['authorization' => 'api_key', 'api_access_token' => '']);
    $this->assertSame('token-in-config', $this->storedSettings()['api_access_token']);
    $this->assertSame([], $this->deprecations);

    $this->submitForm(['authorization' => 'api_key', 'api_access_token' => 'typed']);
    $this->assertSame('typed', $this->storedSettings()['api_access_token']);
    $this->assertCount(1, $this->deprecations);

    $this->storeSettings('basic', '', 'pass-in-config');
    $this->submitForm(['authorization' => 'basic', 'basic_auth_password' => '']);
    $this->assertSame('pass-in-config', $this->storedSettings()['basic_auth_password']);
  }

  /**
   * A blank secret is refused when none is stored nor set in settings.php.
   */
  public function testFormRequiresSecret(): void {
    $this->storeSettings('api_key', '', '');
    $form_state = $this->submitForm(['authorization' => 'api_key', 'api_access_token' => ''], FALSE);
    $this->assertArrayHasKey('api_access_token', $form_state->getErrors());
  }

  /**
   * With settings.php, saving the form removes the secret from the config.
   */
  public function testFormRemovesStoredSecretWhenSettingsGiveIt(): void {
    $this->setSettingsSecret('api_access_token', 'token-in-settings');
    $this->submitForm(['authorization' => 'api_key', 'api_access_token' => 'typed']);
    $this->assertSame('', $this->storedSettings()['api_access_token']);
    $this->assertSame([], $this->deprecations);
  }

  /**
   * The preset buttons write no credentials.
   */
  public function testPresetsWriteNoCredentials(): void {
    $form_object = $this->container->get('class_resolver')->getInstanceFromDefinition(VactorySmsSenderSettings::class);
    foreach (['infobip', 'twilio'] as $preset) {
      $this->storeSettings('api_key', 'token-in-config', 'pass-in-config');
      $form = [];
      $form_state = (new FormState())->setTriggeringElement(['#name' => $preset]);
      $form_object->autoConfigurateSubmit($form, $form_state);
      $stored = $this->storedSettings();
      $this->assertSame('', $stored['api_access_token'], $preset);
      $this->assertSame('', $stored['basic_auth_password'], $preset);
      $this->assertDoesNotMatchRegularExpression('/[0-9a-f]{32}/', json_encode($stored), $preset);
    }
  }

  /**
   * The settings follow their schema: saved by the form, preset, or older.
   *
   * Config saves are checked against the schema in kernel tests too.
   */
  public function testSettingsFollowSchema(): void {
    $typed_config = $this->container->get('config.typed');
    $this->submitForm(['authorization' => 'api_key', 'api_access_token' => 'typed']);
    $this->assertConfigSchemaByName('vactory_sms_sender.settings');

    $this->storeSettings('basic', '', 'pass-in-config');
    $this->submitForm(['authorization' => 'basic', 'basic_auth_password' => '']);
    $this->assertConfigSchemaByName('vactory_sms_sender.settings');

    $form_object = $this->container->get('class_resolver')->getInstanceFromDefinition(VactorySmsSenderSettings::class);
    $form = [];
    $form_object->autoConfigurateSubmit($form, (new FormState())->setTriggeringElement(['#name' => 'twilio']));
    $this->assertConfigSchemaByName('vactory_sms_sender.settings');

    // Settings exported by sites never saved through the form.
    $older = ['endpoint' => NULL, 'from' => NULL, 'authorization' => NULL] + $this->storedSettings();
    $this->assertConfigSchema($typed_config, 'vactory_sms_sender.settings', $older);
  }

  /**
   * Submits the settings form.
   */
  private function submitForm(array $values, bool $expect_valid = TRUE): FormState {
    $form_state = (new FormState())->setValues($values + [
      'endpoint' => 'https://sms.example.com/send',
      'from' => 'Site',
      'api_key_add_to' => 'header',
      'api_key_query_param_name' => '',
      'api_key_header_prefix' => 'App',
      'basic_auth_username' => 'user',
      'api_content_type' => 'json',
      'data_keys' => "sms_from_key|from\nsms_to_key|to\nsms_body_key|text",
      'op' => 'Save configuration',
    ]);
    $this->collectDeprecations(fn () => $this->container->get('form_builder')->submitForm(VactorySmsSenderSettings::class, $form_state));
    if ($expect_valid) {
      $this->assertSame([], $form_state->getErrors());
    }
    $this->container->get('config.factory')->reset();
    return $form_state;
  }

  /**
   * The settings as stored, without settings.php.
   */
  private function storedSettings(): array {
    return $this->container->get('config.storage')->read('vactory_sms_sender.settings');
  }

}
