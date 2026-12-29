<?php

namespace Drupal\vactory_admin_hardening\Routing;

use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Routing\RoutingEvents;
use Symfony\Component\Routing\RouteCollection;

/**
 * Aligns the access of the translation pages of an account on its edit form.
 *
 * The add, edit and delete pages of a translation (content_translation) save
 * the fields of the account itself. Core only checks the translation
 * permissions there; these pages now also ask for the "update" access to the
 * account, as its edit form does: a role without "administer users" only
 * translates its own account (Redmine #73586). Deleting a translation changes
 * the account, it does not delete it: "update" is asked there too ("delete"
 * would follow the "cancel account" permission).
 *
 * The translation pages of the other entity types do not change.
 *
 * @see \Drupal\vactory_admin_hardening\Access\UserTranslationAccessCheck
 */
class UserTranslationRouteSubscriber extends RouteSubscriberBase {

  /**
   * Translation routes of the user entity, from content_translation.
   */
  protected const ROUTES = [
    'entity.user.content_translation_add',
    'entity.user.content_translation_edit',
    'entity.user.content_translation_delete',
  ];

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    foreach (self::ROUTES as $name) {
      // Added to the requirements of core: all of them must allow.
      $collection->get($name)?->setRequirement('_vactory_admin_hardening_user_update', 'TRUE');
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After ContentTranslationRouteSubscriber (-210), which adds the routes.
    $events[RoutingEvents::ALTER] = ['onAlterRoutes', -220];
    return $events;
  }

}
