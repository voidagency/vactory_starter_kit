<?php

namespace Drupal\vactory_user;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceProviderBase;

/**
 * Turns persistent login off on a site with two-factor authentication.
 *
 * A persistent login cookie opens a session without the login form, so
 * without the second factor asked by the tfa module. When tfa is enabled, the
 * token handler of persistent_login is left out of authentication (provider
 * of persistent_login 2.x) and of the request and response events (cookie
 * read by persistent_login 1.x, cookie set by both). The module stays
 * installed; the container is rebuilt when tfa is enabled or uninstalled.
 */
class VactoryUserServiceProvider extends ServiceProviderBase {

  /**
   * Container parameter: TRUE when persistent login is turned off.
   */
  public const PERSISTENT_LOGIN_DISABLED = 'vactory_user.persistent_login_disabled';

  /**
   * Modules asking for a second factor at login.
   */
  public const SECOND_FACTOR_MODULES = ['tfa'];

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    $modules = $container->hasParameter('container.modules') ? $container->getParameter('container.modules') : [];
    $disabled = (bool) array_intersect_key(array_flip(self::SECOND_FACTOR_MODULES), $modules);
    $container->setParameter(self::PERSISTENT_LOGIN_DISABLED, $disabled);
    if (!$disabled || !$container->hasDefinition('persistent_login.token_handler')) {
      return;
    }
    $container->getDefinition('persistent_login.token_handler')
      ->clearTag('authentication_provider')
      ->clearTag('event_subscriber');
  }

}
