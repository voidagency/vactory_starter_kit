<?php

namespace Drupal\vactory_dynamic_field_brightcove\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * {@inheritdoc}
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'vactory_dynamic_field_brightcove_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [
      'vactory_dynamic_field_brightcove.settings',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {

    $config = $this->config('vactory_dynamic_field_brightcove.settings');

    $form['general'] = [
      '#type'  => 'fieldset',
      '#title' => $this->t('General Settings'),
    ];

    $form['general']['account_id'] = [
      '#type'          => 'textfield',
      '#title'         => $this->t('Account Id'),
      '#required'      => TRUE,
      '#description'   => $this->t('Account Id from the brightcove platform'),
      '#default_value' => $config->get('account_id'),
    ];

    return parent::buildForm($form, $form_state);

  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = $form_state->getValues();
    $this->config('vactory_dynamic_field_brightcove.settings')
      ->set('account_id', $values['account_id'])
      ->save();

    parent::submitForm($form, $form_state);

  }

}
