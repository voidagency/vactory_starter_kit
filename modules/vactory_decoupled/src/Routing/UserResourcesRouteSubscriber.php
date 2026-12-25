<?php

namespace Drupal\vactory_decoupled\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\vactory_decoupled\Resource\UserPasswordReset;
use Symfony\Component\Routing\RouteCollection;

/**
 * Serves the password reset route of jsonapi_user_resources by our resource.
 *
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordReset
 */
class UserResourcesRouteSubscriber extends RouteSubscriberBase {

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    $route = $collection->get('jsonapi_user_resources.password_reset');
    if ($route) {
      $route->setDefault('_jsonapi_resource', UserPasswordReset::class);
    }
  }

}
