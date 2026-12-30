<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the HTML pages of the back end to the front (BASE_FRONTEND_URL).
 *
 * - The "not found" page (route system.404) redirects to the same path on
 *   the front.
 * - Any HTML page requested on the media domain (host of BASE_MEDIA_URL) or
 *   on an "api." domain redirects to the "not found" page of the front. The
 *   media domain redirect can be turned off by a site:
 *   vactory_decoupled.settings:redirect_media_domain set to FALSE.
 *
 * A file path is never redirected: a missing file stays a 404 of the back
 * end. A front that relays these paths to the back end (proxy that follows
 * the redirects) would get the redirect to itself and relay it again, without
 * end. File paths: the public files directory (image styles included) and
 * /system/files, with or without a language prefix, and any path whose last
 * segment has a file extension (sitemap.xml, robots.txt, .json, .pdf,
 * images...), except .html and .htm, extensions of page aliases.
 *
 * The redirect replaces the response: the page cache keeps the redirect, not
 * the page it replaces, and every request gets the same answer. It used to be
 * sent from hook_preprocess_page() while the page was rendered: the first
 * request got the redirect, the next ones the page from the cache (Redmine
 * #72273).
 */
class FrontendRedirectSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StreamWrapperManagerInterface $streamWrapperManager,
  ) {}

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
    if (!$frontend_url || !$event->isMainRequest()) {
      return;
    }
    $host = $event->getRequest()->getHttpHost();
    $redirect = str_starts_with($host, 'api.');
    // Varies by the domain: the same route answers a page on the other
    // domains, also in the dynamic page cache.
    $cacheability = (new CacheableMetadata())->setCacheContexts(['url.site']);
    if (!$redirect && $this->isMediaDomain($host)) {
      $settings = $this->configFactory->get('vactory_decoupled.settings');
      // A config without the key (exported before it existed) redirects.
      $redirect = $settings->get('redirect_media_domain') !== FALSE;
      // The page or the redirect follows the setting when it changes.
      $cacheability->addCacheableDependency($settings);
      if (!$redirect) {
        $event->getResponse()->addCacheableDependency($cacheability);
      }
    }
    if ($redirect) {
      $response = new TrustedRedirectResponse($frontend_url . '/not-found');
      $response->addCacheableDependency($cacheability);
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
    if (!$event->getResponse() instanceof HtmlResponse || $this->isFilePath($event->getRequest()->getPathInfo())) {
      return '';
    }
    return (string) Settings::get('BASE_FRONTEND_URL', '');
  }

  /**
   * Whether the path is the path of a file.
   *
   * Paths in the directory of the public files, as served by the web server
   * (image styles included), and private files (/system/files), also after a
   * language prefix; paths whose last segment has a file extension, other
   * than .html or .htm.
   */
  protected function isFilePath(string $path): bool {
    $page_extensions = ['html', 'htm'];
    if (preg_match('/\.([a-z][a-z0-9]*)$/i', basename($path), $match) && !in_array(strtolower($match[1]), $page_extensions, TRUE)) {
      return TRUE;
    }
    $directories = ['system/files/'];
    $public = $this->streamWrapperManager->getViaScheme('public');
    if ($public instanceof LocalStream) {
      $directories[] = trim($public->getDirectoryPath(), '/') . '/';
    }
    $prefixes = [''];
    foreach ($this->languagePrefixes() as $language_prefix) {
      $prefixes[] = $language_prefix . '/';
    }
    foreach ($prefixes as $prefix) {
      foreach ($directories as $directory) {
        if (str_starts_with($path, '/' . $prefix . $directory)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * The language prefixes of the paths (language URL negotiation).
   *
   * @return string[]
   *   The non-empty prefixes, none without the language module.
   */
  protected function languagePrefixes(): array {
    $prefixes = $this->configFactory->get('language.negotiation')->get('url.prefixes') ?? [];
    return array_filter(array_map('strval', $prefixes), 'strlen');
  }

  /**
   * Whether the host is the media domain (host of BASE_MEDIA_URL).
   */
  protected function isMediaDomain(string $host): bool {
    $media_host = parse_url(Settings::get('BASE_MEDIA_URL', ''), PHP_URL_HOST);
    return $media_host && $media_host === $host;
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
