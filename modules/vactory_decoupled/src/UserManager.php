<?php

namespace Drupal\vactory_decoupled;

use Drupal\social_auth\User\UserManager as SocialAuthUserManager;

/**
 * Social Auth user manager, with helpers opened to the decoupled login.
 *
 * The overrides make protected methods of social_auth public: the decoupled
 * login (SimpleOauthAuthenticationProvider) calls userPictureEnabled(), and
 * projects may call generateUniqueUsername() on this service.
 */
class UserManager extends SocialAuthUserManager {

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
  public function generateUniqueUsername(string $name): string {
    return parent::generateUniqueUsername($name);
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Generic.CodeAnalysis.UselessOverridingMethod.Found
  public function userPictureEnabled(): bool {
    return parent::userPictureEnabled();
  }

}
