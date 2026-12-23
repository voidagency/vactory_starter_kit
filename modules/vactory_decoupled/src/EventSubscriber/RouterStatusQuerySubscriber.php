<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\vactory_decoupled\BlocksManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Restores the front's parameters glued to routerStatus.
 *
 * Why: for an error page (404, 403), the router gives jsonapi.individual with
 * "?routerStatus=404", read by BlocksManager to show the blocks of that
 * status. The fronts (the client of vactory_next and the clients written in
 * the projects) build the node request as individual . "?" . params. The URL
 * then has two "?":
 * @code
 * /api/node/vactory_page/UUID?routerStatus=404?include=a&fields[x]=y
 * @endcode
 * and PHP reads routerStatus as "404?include=a": the first parameter of the
 * front ("include" or "fields") is lost, the error page comes without its
 * relations or with all its fields.
 *
 * What: before any controller, a routerStatus value that holds "?" is split.
 * The status is kept, and the rest is parsed as query parameters and added to
 * the request, without overriding a parameter already present (an array
 * parameter is merged). A well-formed URL is not touched.
 *
 * Redmine #71928.
 */
class RouterStatusQuerySubscriber implements EventSubscriberInterface {

  /**
   * Splits a routerStatus value that holds the front's parameters.
   */
  public function onRequest(RequestEvent $event): void {
    $query = $event->getRequest()->query;
    $status = $query->get(BlocksManager::RESPONSE_STATUS_QUERY_PARAMETER);
    if (!is_string($status) || !str_contains($status, '?')) {
      return;
    }
    [$status, $rest] = explode('?', $status, 2);
    $query->set(BlocksManager::RESPONSE_STATUS_QUERY_PARAMETER, $status);
    parse_str($rest, $glued);
    foreach ($glued as $name => $value) {
      $current = $query->all()[$name] ?? NULL;
      if ($current === NULL) {
        $query->set($name, $value);
      }
      elseif (is_array($current) && is_array($value)) {
        // An array parameter (fields[...], filter[...], page[...]) can be
        // split: its first element glued to routerStatus, the others well
        // parsed. Both parts apply; on the same key, the well-parsed one wins.
        $query->set($name, array_replace_recursive($value, $current));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before routing (32) and before any controller reads the query.
    return [KernelEvents::REQUEST => ['onRequest', 300]];
  }

}
