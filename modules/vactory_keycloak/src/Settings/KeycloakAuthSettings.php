<?php

namespace Drupal\vactory_keycloak\Settings;

use Drupal\social_auth\Settings\SettingsBase;

/**
 * Defines methods to get Social Auth Keycloak settings.
 *
 * The client id and secret stay in app_client_id and app_client_secret of
 * vactory_keycloak.settings (projects export this config): social_auth's
 * getClientId() and getClientSecret() read them.
 */
class KeycloakAuthSettings extends SettingsBase implements KeycloakAuthSettingsInterface {

  /**
   * Application server url.
   *
   * @var string|null
   */
  protected $appServerUrl;

  /**
   * Application realm.
   *
   * @var string|null
   */
  protected $appRealm;

  /**
   * Disable the certificate verification.
   *
   * @var bool|null
   */
  protected $noVerify;

  /**
   * {@inheritdoc}
   */
  public function getAppServerUrl() {
    if (!$this->appServerUrl) {
      $this->appServerUrl = $this->config->get('app_server_url');
    }
    return $this->appServerUrl;
  }

  /**
   * {@inheritdoc}
   */
  public function getAppRealm() {
    if (!$this->appRealm) {
      $this->appRealm = $this->config->get('app_realm');
    }
    return $this->appRealm;
  }

  /**
   * {@inheritdoc}
   */
  public function getClientId(): ?string {
    if (!$this->clientId) {
      $this->clientId = $this->config->get('app_client_id') ?: NULL;
    }
    return $this->clientId;
  }

  /**
   * {@inheritdoc}
   */
  public function getClientSecret(): ?string {
    if (!$this->clientSecret) {
      $this->clientSecret = $this->config->get('app_client_secret') ?: NULL;
    }
    return $this->clientSecret;
  }

  /**
   * {@inheritdoc}
   */
  public function getAppClientId() {
    return $this->getClientId();
  }

  /**
   * {@inheritdoc}
   */
  public function getAppClientSecret() {
    return $this->getClientSecret();
  }

  /**
   * Whether the TLS certificate of Keycloak is not verified.
   */
  public function noCertVerification() {
    if (!$this->noVerify) {
      $this->noVerify = $this->config->get('no_verify');
    }
    return $this->noVerify;
  }

}
