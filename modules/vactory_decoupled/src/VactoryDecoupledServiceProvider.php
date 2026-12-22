<?php

namespace Drupal\vactory_decoupled;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Alter services.
 */
class VactoryDecoupledServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    // Alter simple oauth authentication service.
    if ($container->hasDefinition('simple_oauth.authentication.simple_oauth')) {
      $definition = $container->getDefinition('simple_oauth.authentication.simple_oauth');
      // Same constructor arguments as simple_oauth 6's provider.
      $definition->setClass('Drupal\vactory_decoupled\SimpleOauthAuthenticationProvider');
      $definition->addMethodCall('setSocialServices', [
        new Reference('state'),
        new Reference('logger.factory'),
      ]);
    }
  }

}
