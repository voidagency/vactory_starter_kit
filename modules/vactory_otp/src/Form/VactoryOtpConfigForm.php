<?php

namespace Drupal\vactory_otp\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * OTP Module configuration.
 *
 * Class VactoryOtpConfigForm.
 */
class VactoryOtpConfigForm extends ConfigFormBase {

  /**
   * Function get Editable Config Names.
   */
  protected function getEditableConfigNames() {
    return [
      'vactory_otp.settings',
    ];
  }

  /**
   * Function Get Form Id.
   */
  public function getFormId() {
    return 'vactory_otp_settings_form';
  }

  /**
   * Function build Form.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('vactory_otp.settings');
    $form = parent::buildForm($form, $form_state);

    $form['url'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Url'),
      '#required' => TRUE,
      '#default_value' => $config->get('url'),
    ];

    $help = $this->t("Set the API key in settings.php rather than here, so that it is not exported with the config: \$config['vactory_otp.settings']['api_key'] = getenv('...'); A key saved here is deprecated and will no longer be read in vactory_starter_kit 3.6.0.");
    if (vactory_otp_api_key_is_overridden()) {
      $form['otp_api_key'] = [
        '#type' => 'item',
        '#title' => $this->t('Api Key'),
        '#markup' => $this->t('The API key is set in settings.php.'),
      ];
    }
    else {
      // The key is never sent back to the browser.
      $form['otp_api_key'] = [
        '#type' => 'password',
        '#title' => $this->t('Api Key'),
        '#required' => !$config->get('api_key'),
        '#description' => ($config->get('api_key') ? $this->t("An API key is set; keep the field blank to keep it.") . ' ' : '') . $help,
      ];
    }

    $form['from'] = [
      '#type' => 'textfield',
      '#title' => $this->t('From'),
      '#required' => TRUE,
      '#default_value' => $config->get('from'),
    ];

    $form['cooldown'] = [
      '#type' => 'number',
      '#title' => $this->t('Cooldown (in seconds)'),
      '#required' => TRUE,
      '#default_value' => $config->get('cooldown'),
    ];

    $form['default_sms_body'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Default SMS Body'),
      '#default_value' => $config->get('default_sms_body'),
      '#description' => "Use !otp for OTP",
    ];

    $form['default_mail_subject'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Default Email Subject'),
      '#default_value' => $config->get('default_mail_subject'),
    ];

    $form['default_mail_body'] = [
      '#type' => 'text_format',
      '#title' => $this->t('Default Mail Body'),
      '#format' => 'full_html',
      '#default_value' => $config->get('default_mail_body')['value'] ?? '',
      '#description' => "Use !otp for OTP",
    ];

    $form['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Enregistrer la configuration'),
      '#button_type' => 'primary',
    ];

    return $form;
  }

  /**
   * Function Submittion Form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $config = $this->config('vactory_otp.settings');

    $config->set('url', $form_state->getValue('url'));
    if (vactory_otp_api_key_is_overridden()) {
      // The key of settings.php is used: none is kept in the config.
      $config->set('api_key', '');
    }
    elseif (($api_key = trim((string) $form_state->getValue('otp_api_key'))) !== '') {
      $config->set('api_key', $api_key);
      vactory_otp_api_key_deprecated();
      $this->messenger()->addWarning($this->t('The API key is saved in the config, exported with it: set it in settings.php instead.'));
    }
    $config->set('from', $form_state->getValue('from'));
    $config->set('cooldown', $form_state->getValue('cooldown'));
    $config->set('default_sms_body', $form_state->getValue('default_sms_body'));
    $config->set('default_mail_subject', $form_state->getValue('default_mail_subject'));
    $config->set('default_mail_body', $form_state->getValue('default_mail_body'));

    $config->save();

    parent::submitForm($form, $form_state);
  }

}
