<?php

namespace Drupal\vactory_keycloak\User;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\social_auth\User\UserAuthenticator;
use Drupal\user\UserInterface;

/**
 * Social Auth authenticator: account linking by email for Keycloak.
 *
 * Replaces the class of the social_auth.user_authenticator service. For the
 * vactory_keycloak network, a Keycloak identity is not linked by its email
 * to an existing account when Keycloak did not verify that email, nor to the
 * super admin or an account with an admin role (Redmine #71367, #72183). An
 * identity already linked still logs in. Other networks are unchanged.
 */
class KeycloakUserAuthenticator extends UserAuthenticator {

  /**
   * Network plugin id of vactory_keycloak.
   */
  public const NETWORK = 'vactory_keycloak';

  /**
   * Key of the additional data that carries the email_verified claim.
   */
  public const EMAIL_VERIFIED = 'email_verified';

  /**
   * {@inheritdoc}
   */
  public function authenticateWithEmail(string $email, string $provider_user_id, string $token, ?array $data): bool {
    if ($this->getPluginId() === self::NETWORK) {
      $account = $this->userManager->loadUserByProperty('mail', $email);
      if ($account instanceof UserInterface && !$this->keycloakLinkAllowed($account, $data)) {
        $this->loggerFactory->get(self::NETWORK)
          ->warning('Keycloak login refused: account @uid not linked by its email.', ['@uid' => $account->id()]);
        $this->nullifySessionKeys();
        // The email message whatever the account: an admin account is not
        // disclosed.
        $message = empty($data[self::EMAIL_VERIFIED])
          ? $this->t('Your email address is not verified in Keycloak. Verify it in your Keycloak account, then sign in again, or contact the administrator.')
          : $this->t('You could not be authenticated, please contact the administrator.');
        $this->messenger->addError($message);
        $this->response = $this->getLoginFormRedirection();
        return TRUE;
      }
    }
    return parent::authenticateWithEmail($email, $provider_user_id, $token, $data);
  }

  /**
   * Whether a Keycloak identity may be linked to an account by its email.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account with the same email.
   * @param array|null $data
   *   Additional data of the identity (KeycloakAuthManager::getUserInfo()).
   */
  protected function keycloakLinkAllowed(UserInterface $account, ?array $data): bool {
    if (empty($data[self::EMAIL_VERIFIED]) || (int) $account->id() === 1) {
      return FALSE;
    }
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple($account->getRoles(TRUE));
    foreach ($roles as $role) {
      if ($role->isAdmin()) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Sets the entity type manager (method call added by the service provider).
   *
   * The parent declares the property but its constructor does not set it.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function setEntityTypeManager(EntityTypeManagerInterface $entity_type_manager): void {
    $this->entityTypeManager = $entity_type_manager;
  }

}
