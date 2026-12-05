<?php

namespace Drupal\vactory_phone_auth_decoupled;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\vactory_phone_auth_decoupled\Repositories\UserRepository;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Class lld core service provider.
 */
class VactoryPhoneAuthDecoupledServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    $phone_auth = \Drupal::config('vactory_phone_auth_decoupled.settings')->get('phone_auth_enable');
    // simple_oauth 6: the password grant and its user repository come from
    // simple_oauth_password_grant.
    $service_id = 'simple_oauth_password_grant.repositories.user';
    if (isset($phone_auth) && $phone_auth === 1 && $container->hasDefinition($service_id)) {
      $container->getDefinition($service_id)
        ->setClass(UserRepository::class)
        ->setArguments([new Reference('user.auth')]);
    }
  }

}
