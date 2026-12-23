<?php

namespace Drupal\vactory_decoupled_router\EventSubscriber;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableResponseInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * The page cache keeps an answer of the router no longer than its max-age.
 *
 * The page cache of core ignores the max-age of a response: it reads the
 * expiry from the Expires header, which the core response subscriber sets in
 * the past when the site sends no Cache-Control max-age (the default). An
 * answer of the router with a limited max-age (a "not found") then stayed in
 * the page cache until the next edit of a page. Its Expires header is set
 * from its max-age, after the core subscriber. The Cache-Control header is
 * not changed: it is the one browsers and proxies follow.
 *
 * Redmine #71454.
 *
 * @see \Drupal\page_cache\StackMiddleware\PageCache::storeResponse()
 */
class PageCacheExpirySubscriber implements EventSubscriberInterface {

  /**
   * The route of the router.
   */
  const ROUTE = 'vactory_decoupled_router.path_translation';

  /**
   * Sets the Expires header of an answer of the router from its max-age.
   */
  public function onResponse(ResponseEvent $event): void {
    $request = $event->getRequest();
    $response = $event->getResponse();
    if (!$event->isMainRequest()
      || $request->attributes->get('_route') !== self::ROUTE
      || !$response instanceof CacheableResponseInterface) {
      return;
    }
    $max_age = $response->getCacheableMetadata()->getCacheMaxAge();
    if ($max_age === Cache::PERMANENT || $max_age <= 0) {
      return;
    }
    $request_time = (int) $request->server->get('REQUEST_TIME');
    $response->setExpires(new \DateTime('@' . ($request_time + $max_age)));
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After \Drupal\Core\EventSubscriber\FinishResponseSubscriber (0).
    return [KernelEvents::RESPONSE => ['onResponse', -100]];
  }

}
