<?php

namespace Drupal\vactory_keycloak;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\social_auth\User\UserAuthenticator;
use Drupal\vactory_keycloak\User\KeycloakUserAuthenticator;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Account linking rules of the Keycloak login (Redmine #72183).
 */
class VactoryKeycloakServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    if (!$container->hasDefinition('social_auth.user_authenticator')) {
      return;
    }
    $definition = $container->getDefinition('social_auth.user_authenticator');
    // A class set by another module is kept.
    if ($definition->getClass() === UserAuthenticator::class) {
      $definition->setClass(KeycloakUserAuthenticator::class);
      $definition->addMethodCall('setEntityTypeManager', [new Reference('entity_type.manager')]);
    }
  }

}
