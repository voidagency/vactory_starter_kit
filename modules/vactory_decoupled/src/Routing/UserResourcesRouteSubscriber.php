<?php

namespace Drupal\vactory_decoupled\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Site\Settings;
use Drupal\vactory_decoupled\Resource\UserPasswordReset;
use Drupal\vactory_decoupled\Resource\UserPasswordUpdate;
use Symfony\Component\Routing\RouteCollection;

/**
 * Serves the password routes of jsonapi_user_resources by our resources.
 *
 * - jsonapi_user_resources.password_reset (POST
 *   /{prefix}/user/password/reset) stays open: it takes no code and changes
 *   no account; it sends the reset e-mail to the owner of the account, with
 *   the same answer for all and a limit of requests.
 * - jsonapi_user_resources.password_update (PATCH
 *   /{prefix}/user/{user}/password/update) changes a password without a
 *   session, from a one-time login code. It is closed for everyone (403)
 *   unless the site reopens it in settings.php, then rebuilds the router
 *   ("drush cr"):
 *
 * @code
 * $settings['vactory_decoupled_allow_password_update'] = TRUE;
 * @endcode
 *
 * Only the boolean TRUE reopens it. Reopened or not, an account that has no
 * password is refused. Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordReset
 * @see \Drupal\vactory_decoupled\Resource\UserPasswordUpdate
 */
class UserResourcesRouteSubscriber extends RouteSubscriberBase {

  /**
   * Setting that reopens the password update route: TRUE.
   */
  const ALLOW_PASSWORD_UPDATE_SETTING = 'vactory_decoupled_allow_password_update';

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    $route = $collection->get('jsonapi_user_resources.password_reset');
    if ($route) {
      $route->setDefault('_jsonapi_resource', UserPasswordReset::class);
    }
    $route = $collection->get('jsonapi_user_resources.password_update');
    if ($route) {
      $route->setDefault('_jsonapi_resource', UserPasswordUpdate::class);
      // Strictly TRUE: "1", 1 or a list reopen nothing.
      if (Settings::get(self::ALLOW_PASSWORD_UPDATE_SETTING, FALSE) !== TRUE) {
        $route->setRequirement('_access', 'FALSE');
      }
    }
  }

}
