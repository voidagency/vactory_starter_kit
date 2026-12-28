<?php

namespace Drupal\vactory_decoupled\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\vactory_decoupled\Resource\UserPasswordReset;
use Drupal\vactory_decoupled\Resource\UserPasswordUpdate;
use Symfony\Component\Routing\RouteCollection;

/**
 * Serves the password routes of jsonapi_user_resources by our resources.
 *
 * - jsonapi_user_resources.password_reset: request of the reset e-mail;
 * - jsonapi_user_resources.password_update: password change with a one-time
 *   login code (Redmine #73457).
 *
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordReset
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordUpdate
 */
class UserResourcesRouteSubscriber extends RouteSubscriberBase {

  /**
   * Resources, keyed by route name.
   */
  const RESOURCES = [
    'jsonapi_user_resources.password_reset' => UserPasswordReset::class,
    'jsonapi_user_resources.password_update' => UserPasswordUpdate::class,
  ];

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    foreach (self::RESOURCES as $name => $resource) {
      $collection->get($name)?->setDefault('_jsonapi_resource', $resource);
    }
  }

}
