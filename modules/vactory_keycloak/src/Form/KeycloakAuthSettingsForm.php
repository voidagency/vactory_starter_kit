<?php

namespace Drupal\vactory_keycloak\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\social_auth\Form\SocialAuthSettingsForm;
use Drupal\social_auth\Plugin\Network\NetworkInterface;

/**
 * Settings form for Social Auth Keycloak.
 *
 * Keeps the keys of vactory_keycloak.settings (app_server_url, app_realm,
 * app_client_id, app_client_secret, scopes, no_verify) and social_auth's
 * common settings.
 */
class KeycloakAuthSettingsForm extends SocialAuthSettingsForm {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'vactory_keycloak_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return array_merge(
      parent::getEditableConfigNames(),
      ['vactory_keycloak.settings']
    );
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NetworkInterface $network = NULL): array {
    // The form always edits the Keycloak network.
    $keycloak = $this->networkManager->createInstance('vactory_keycloak');
    $form = parent::buildForm($form, $form_state, $keycloak);
    $config = $this->config('vactory_keycloak.settings');

    // social_auth's client_id / client_secret keys are not used: the
    // Keycloak client stays in app_client_id / app_client_secret.
    unset($form['network']['client_id'], $form['network']['client_secret'], $form['network']['advanced']['endpoints']);
    $form['network']['#description'] = $this->t('You need to first create an Application client on your Keycloak server.');

    $form['network']['app_server_url'] = [
      '#type' => 'textfield',
      '#required' => TRUE,
      '#title' => $this->t('Server URL'),
      '#default_value' => $config->get('app_server_url'),
      '#description' => $this->t('Example https://localhost:8443/auth'),
      '#weight' => -10,
    ];
    $form['network']['app_realm'] = [
      '#type' => 'textfield',
      '#required' => TRUE,
      '#title' => $this->t('Application Realm'),
      '#default_value' => $config->get('app_realm'),
      '#weight' => -9,
    ];
    $form['network']['app_client_id'] = [
      '#type' => 'textfield',
      '#required' => TRUE,
      '#title' => $this->t('App Client ID'),
      '#default_value' => $config->get('app_client_id'),
      '#weight' => -8,
    ];
    $form['network']['app_client_secret'] = [
      '#type' => 'textfield',
      '#title' => $this->t('App client secret'),
      '#default_value' => $config->get('app_client_secret'),
      '#weight' => -7,
    ];
    $form['network']['authorized_redirect_url']['#title'] = $this->t('Valid OAuth redirect URIs');
    $form['network']['authorized_redirect_url']['#description'] = $this->t('Copy this value to <em>Valid OAuth redirect URIs</em> field of your Keycloak App settings.');

    $form['network']['advanced']['no_verify'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('No cert verification'),
      '#default_value' => $config->get('no_verify'),
    ];
    $form['network']['advanced']['scopes']['#description'] = $this->t("Define any additional scopes to be requested, separated by a comma. The scope 'profile' is always requested.");

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $values = $form_state->getValues();
    $this->config('social_auth.settings')
      ->set('post_login', $values['post_login'])
      ->set('user_allowed', $values['user_allowed'])
      ->set('redirect_user_form', $values['redirect_user_form'])
      ->set('disable_admin_login', $values['disable_admin_login'])
      ->set('disabled_roles', $values['disabled_roles'])
      ->save();

    $this->config('vactory_keycloak.settings')
      ->set('app_server_url', $values['app_server_url'])
      ->set('app_realm', $values['app_realm'])
      ->set('app_client_id', $values['app_client_id'])
      ->set('app_client_secret', $values['app_client_secret'])
      ->set('oauth_redirect_url', $values['authorized_redirect_url'])
      ->set('scopes', $values['scopes'])
      ->set('no_verify', $values['no_verify'])
      ->save();

    // Not SocialAuthSettingsForm::submitForm(): it writes client_id and
    // client_secret keys that vactory_keycloak does not use.
    ConfigFormBase::submitForm($form, $form_state);
  }

}
