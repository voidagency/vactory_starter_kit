<?php

namespace Drupal\vactory_keycloak\Controller;

use Drupal\social_auth\Controller\OAuth2ControllerBase;
use Drupal\social_auth\Plugin\Network\NetworkInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Returns responses for the Keycloak login routes.
 *
 * The routes keep their paths (user/login/keycloak and its callback) and have
 * no {network} parameter: the network is always vactory_keycloak.
 */
class KeycloakAuthController extends OAuth2ControllerBase {

  /**
   * Response for path 'user/login/keycloak': redirects to Keycloak.
   */
  public function redirectToKeycloak(): Response {
    return $this->redirectToProvider($this->keycloakNetwork());
  }

  /**
   * Response for path 'user/login/keycloak/callback'.
   *
   * Keycloak returns the user here after user has authenticated.
   */
  public function keycloakCallback(): RedirectResponse {
    // Authentication refused or cancelled on Keycloak.
    if ($this->request->getCurrentRequest()->query->has('error')) {
      $this->messenger->addError($this->t('You could not be authenticated.'));
      return $this->redirect('user.login');
    }
    return $this->callback($this->keycloakNetwork());
  }

  /**
   * The Keycloak network plugin.
   */
  protected function keycloakNetwork(): NetworkInterface {
    return $this->networkManager->createInstance('vactory_keycloak');
  }

}
