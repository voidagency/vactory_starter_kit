<?php

namespace Drupal\vactory_decoupled;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;
use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher;
use Drupal\vactory_decoupled\Cache\SubRequestNormalizationCacher;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Alter services.
 */
class VactoryDecoupledServiceProvider extends ServiceProviderBase {

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    // Normalizations of the JSON:API sub-requests cached with the contexts of
    // their own request (Redmine #72667). Left as is when another module
    // replaced the class.
    if ($container->hasDefinition('jsonapi.normalization_cacher')) {
      $definition = $container->getDefinition('jsonapi.normalization_cacher');
      if ($definition->getClass() === ResourceObjectNormalizationCacher::class) {
        $definition->setClass(SubRequestNormalizationCacher::class);
      }
    }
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
