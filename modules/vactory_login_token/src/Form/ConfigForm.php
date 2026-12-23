<?php

namespace Drupal\vactory_login_token\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_login_token\Controller\TokenGenerateController;

/**
 * Class Config Form.
 */
class ConfigForm extends ConfigFormBase {

  /**
   * Function Get Form Id.
   */
  public function getFormId() {
    return 'token_login_settings';
  }

  /**
   * Function build Form.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = $this->config('vactory_login_token.settings');
    // A login link works once, for 24 hours at most (Redmine #71850).
    $form['expiration_time'] = [
      '#type' => 'number',
      '#title' => $this->t('Expiration'),
      '#required' => TRUE,
      '#min' => 60,
      '#max' => TokenGenerateController::MAX_LIFETIME,
      '#default_value' => $config->get('expiration_time'),
      '#description' => $this->t('Expiration des liens en secondes, 86400 (24 heures) au plus. Un lien ne sert qu’une fois.'),
    ];
    $form['destination'] = [
      '#type' => 'textfield',
      '#title' => 'destination',
      '#default_value' => $config->get('destination'),
      '#description' => $this->t("Ce champ n'est pas obligatoire, distination par defaut: profile de utilisateur"),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * Funtion Submit Form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $config = $this->config('vactory_login_token.settings');
    $config->set('expiration_time', (int) $values['expiration_time'])
      ->set('destination', $values['destination'])
      ->save();
    parent::submitForm($form, $form_state);
  }

  /**
   * Function Get Editable Config Names.
   */
  public function getEditableConfigNames() {
    return [
      'vactory_login_token.settings',
    ];
  }

}
