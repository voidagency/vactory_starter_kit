<?php

namespace Drupal\vactory_phone_auth_decoupled;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\vactory_phone_auth_decoupled\Repositories\UserRepository;

/**
 * Puts the phone number login in the password grant's user repository.
 */
class VactoryPhoneAuthDecoupledServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   *
   * Simple_oauth 6: the password grant and its user repository come from
   * simple_oauth_password_grant. The repository keeps its arguments; the
   * phone_auth_enable setting is read at login, not here (the configuration
   * is not available while the container is built, Redmine #72184).
   */
  public function alter(ContainerBuilder $container) {
    $service_id = 'simple_oauth_password_grant.repositories.user';
    if ($container->hasDefinition($service_id)) {
      $container->getDefinition($service_id)->setClass(UserRepository::class);
    }
  }

}
