<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\filter\Entity\FilterFormat;
use Drupal\vactory_otp\Form\VactoryOtpConfigForm;
use Drupal\vactory_otp\Form\VactoryOtpLoginConfig;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The settings of vactory_otp follow their schema (Redmine #73165).
 *
 * Until 3.4.1, the shipped vactory_otp.settings had a default_langcode key
 * without schema and a string default_mail_body where the schema (and the
 * settings form) expect a formatted text; the cooldown and the mail subject
 * the settings form saves had no schema, nor vactory_otp.login_settings.
 * Config is saved under the strict schema check of the Kernel tests, by the
 * installer and by the two settings forms.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class OtpSettingsSchemaTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules live in the profile: they are only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->enableModules(['vactory_sms_sender', 'vactory_otp']);
    $this->installEntitySchema('user');
  }

  /**
   * The shipped settings are installed under the strict schema check.
   */
  public function testShippedSettingsFollowTheSchema(): void {
    $shipped = (new FileStorage(dirname(__DIR__, 3) . '/config/install'))->read('vactory_otp.settings');
    $this->assertIsArray($shipped);
    $this->installConfig(['vactory_otp']);
    $this->assertSame('', $this->config('vactory_otp.settings')->get('default_sms_body'));
    // The shape the settings form saves and the mail template reads
    // (body.text.value), with the code of the mail (Redmine #73622).
    $this->assertSame(['value' => 'Your verification code is: !otp', 'format' => 'full_html'], $this->config('vactory_otp.settings')->get('default_mail_body'));
    $this->assertSame('Your verification code: !otp', $this->config('vactory_otp.settings')->get('default_mail_subject'));
    $this->assertSame(60, $this->config('vactory_otp.settings')->get('cooldown'));
  }

  /**
   * The values the settings form saves follow the schema.
   */
  public function testSettingsFormSavesTypedValues(): void {
    $this->installConfig(['vactory_otp']);
    // The mail body field of the form uses the full_html format.
    FilterFormat::create(['format' => 'full_html', 'name' => 'Full HTML'])->save();
    $this->setUpCurrentUser([], ['use text format full_html']);
    $form_state = (new FormState())->setValues([
      'url' => 'https://sms.example.com/send',
      'otp_api_key' => 'not-a-secret',
      'from' => 'Site',
      'cooldown' => '60',
      'default_sms_body' => 'Code: [otp]',
      'default_mail_subject' => 'Your code',
      'default_mail_body' => ['value' => '<p>Code: [otp]</p>', 'format' => 'full_html'],
    ]);
    $this->container->get('form_builder')->submitForm(VactoryOtpConfigForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());

    $config = $this->config('vactory_otp.settings');
    $this->assertSame(60, $config->get('cooldown'));
    $this->assertSame('Your code', $config->get('default_mail_subject'));
    $this->assertSame('<p>Code: [otp]</p>', $config->get('default_mail_body')['value']);
  }

  /**
   * The values the login settings form saves follow the schema.
   */
  public function testLoginSettingsFormSavesTypedValues(): void {
    $form_state = (new FormState())->setValues([
      'login_field' => 'name',
      'phone_field' => '',
      'email_field' => 'mail',
      'expiration' => '5',
      'canal' => 'email',
    ]);
    $this->container->get('form_builder')->submitForm(VactoryOtpLoginConfig::class, $form_state);
    $this->assertSame([], $form_state->getErrors());

    $config = $this->config('vactory_otp.login_settings');
    $this->assertSame('mail', $config->get('email_field'));
    $this->assertSame(5, $config->get('expiration'));
    $this->assertSame('email', $config->get('canal'));
  }

}
