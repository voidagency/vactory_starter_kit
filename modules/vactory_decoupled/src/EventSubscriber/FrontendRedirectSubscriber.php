<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the HTML pages of the back end to the front (BASE_FRONTEND_URL).
 *
 * - The "not found" page (route system.404) redirects to the same path on
 *   the front.
 * - Any HTML page requested on the media domain (host of BASE_MEDIA_URL) or
 *   on an "api." domain redirects to the "not found" page of the front.
 *
 * The redirect replaces the response: the page cache keeps the redirect, not
 * the page it replaces, and every request gets the same answer. It used to be
 * sent from hook_preprocess_page() while the page was rendered: the first
 * request got the redirect, the next ones the page from the cache (Redmine
 * #72273).
 */
class FrontendRedirectSubscriber implements EventSubscriberInterface {

  /**
   * Replaces the "not found" page by the redirect to the same path.
   *
   * The page is rendered by a sub-request of the exception subscriber, for
   * the requested path; its redirect becomes the response. Runs after the
   * redirect subscriber of core, which would send a redirect to the
   * "destination" query parameter that the exception subscriber adds.
   */
  public function onNotFoundPage(ResponseEvent $event): void {
    $frontend_url = $this->frontendUrl($event);
    $request = $event->getRequest();
    if ($frontend_url && $request->attributes->get(RouteObjectInterface::ROUTE_NAME) === 'system.404') {
      $response = new TrustedRedirectResponse($frontend_url . $request->getPathInfo());
      // Varies by the requested path; cleared with the 404 pages, when content
      // is saved.
      $response->addCacheableDependency((new CacheableMetadata())
        ->setCacheContexts(['url.site', 'url.path'])
        ->setCacheTags(['4xx-response']));
      $event->setResponse($response);
    }
  }

  /**
   * Replaces a page of the media or "api." domain by the "not found" page.
   */
  public function onFrontOnlyDomainPage(ResponseEvent $event): void {
    $frontend_url = $this->frontendUrl($event);
    if ($frontend_url && $event->isMainRequest() && $this->isFrontOnlyDomain($event->getRequest())) {
      $response = new TrustedRedirectResponse($frontend_url . '/not-found');
      // Varies by the domain: the same route answers a page on the other
      // domains, also in the dynamic page cache.
      $response->addCacheableDependency((new CacheableMetadata())->setCacheContexts(['url.site']));
      $event->setResponse($response);
    }
  }

  /**
   * The front URL, for an HTML page of the back end.
   *
   * @return string
   *   BASE_FRONTEND_URL; empty if not set or the response is not a page.
   */
  protected function frontendUrl(ResponseEvent $event): string {
    if (!$event->getResponse() instanceof HtmlResponse) {
      return '';
    }
    return (string) Settings::get('BASE_FRONTEND_URL', '');
  }

  /**
   * Whether the domain only serves the front: media domain or "api." domain.
   */
  protected function isFrontOnlyDomain(Request $request): bool {
    $host = $request->getHttpHost();
    $media_host = parse_url(Settings::get('BASE_MEDIA_URL', ''), PHP_URL_HOST);
    return ($media_host && $media_host === $host) || str_starts_with($host, 'api.');
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      KernelEvents::RESPONSE => [
        // Before the HTML response is processed (attachments, placeholders)
        // and before the dynamic page cache stores it (100).
        ['onFrontOnlyDomainPage', 101],
        // After RedirectResponseSubscriber (0).
        ['onNotFoundPage', -10],
      ],
    ];
  }

}
