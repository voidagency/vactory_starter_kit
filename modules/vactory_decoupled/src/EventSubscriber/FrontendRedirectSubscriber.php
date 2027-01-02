<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Render\HtmlResponse;
use Drupal\Core\Routing\TrustedRedirectResponse;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\StreamWrapper\LocalStream;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Sends the HTML pages of the back end to the front (BASE_FRONTEND_URL).
 *
 * - The "not found" page (route system.404) redirects to the same path on
 *   the front, only for a page asked by a visitor: GET or HEAD request, that
 *   does not ask for JSON, outside the API, OAuth, administration and
 *   technical routes (see NOT_FOUND_KEPT_PREFIXES). Any other request keeps
 *   the 404 of the back end: an API client or the proxy of a front got a
 *   redirect to the front instead (Redmine #72273).
 * - Any HTML page requested on the media domain (host of BASE_MEDIA_URL) or
 *   on an "api." domain redirects to the "not found" page of the front,
 *   except the pages of the back office (administration, accounts, second
 *   factor, OAuth, private space, webform and comment edit forms): a site
 *   whose back office is served on one of these domains keeps its pages
 *   (Redmine #73583). The media domain redirect can be turned off by a site:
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

  /**
   * First path segments whose missing paths stay a 404 of the back end.
   *
   * Checked after the language prefix, if any; a segment matches whole
   * ("/api" and "/api/x", not "/apiculture"). The routes of the API (api;
   * jsonapi, default prefix of JSON:API; the JSON:API prefix of the site, see
   * jsonApiPrefix()), of OAuth, of the administration and of the accounts,
   * and the technical routes of the back end (session, system, batch). A
   * segment that starts with "_" is a technical route too (/_menus,
   * /_translations...), see isKeptNotFound().
   */
  public const NOT_FOUND_KEPT_PREFIXES = [
    'api',
    'jsonapi',
    'oauth',
    'admin',
    'user',
    'session',
    'system',
    'batch',
  ];

  /**
   * Media types of a request that asks for JSON.
   */
  protected const JSON_TYPES = ['application/json', 'application/vnd.api+json'];

  /**
   * First path segments of the pages of the back office.
   *
   * The pages of the administration, of the accounts, of the second factor,
   * of OAuth, and the technical routes of the back end are served by Drupal
   * itself, also on the media domain or on an "api." domain: a site whose
   * back office is served on one of these domains keeps its pages (Redmine
   * #73583).
   */
  public const BACKOFFICE_PREFIXES = [
    'admin',
    'user',
    'tfa',
    'oauth',
    'session',
    'system',
    'batch',
    'espace-prive',
  ];

  /**
   * Routes of the back office shown by Drupal itself.
   *
   * Same routes as hook_preprocess_html() keeps out of the front frame: the
   * pages of the accounts, of the second factor, of the private space, of the
   * webform and comment edit forms, and the OAuth authorization page. The
   * route name is checked, not only the path: a project may alter the path of
   * a route (user.login at /espace-prive/login, for example).
   */
  public const BACKOFFICE_ROUTES = [
    'user.login',
    'user.register',
    'user.pass',
    'user.reset.form',
    'user.logout.confirm',
    'tfa.entry',
    'tfa.login',
    'tfa.overview',
    'tfa.validation.setup',
    'tfa.plugin.reset',
    'tfa.disable',
    'vactory_espace_prive.login',
    'vactory_espace_prive.register',
    'vactory_espace_prive.profile',
    'vactory_espace_prive.cleaned_profile',
    'vactory_espace_prive.edit_password',
    'vactory_espace_prive.password',
    'vactory_espace_prive.user_view',
    'vactory_espace_prive.welcome',
    'entity.user.canonical',
    'oauth2_token.authorize',
    'entity.webform.canonical',
    'entity.comment.edit_form',
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected StreamWrapperManagerInterface $streamWrapperManager,
    protected ?KillSwitch $pageCacheKillSwitch = NULL,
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
    if ($frontend_url && $request->attributes->get(RouteObjectInterface::ROUTE_NAME) === 'system.404' && !$this->isKeptNotFound($request)) {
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
    $request = $event->getRequest();
    if ($this->isBackOfficePage($request)) {
      return;
    }
    $host = $request->getHttpHost();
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
    // Without a trailing slash: the path starts with one. A front URL ending
    // with "/" gave "https://front.example.com//path".
    return rtrim((string) Settings::get('BASE_FRONTEND_URL', ''), '/');
  }

  /**
   * Whether a "not found" answer stays a 404 of the back end.
   *
   * Only a page asked by a visitor goes to the front: GET or HEAD, not a
   * request for JSON, not a path of the API, OAuth, administration or
   * technical routes.
   */
  protected function isKeptNotFound(Request $request): bool {
    if (!in_array($request->getMethod(), ['GET', 'HEAD'], TRUE)) {
      return TRUE;
    }
    if ($this->asksForJson($request)) {
      // The page cache keeps one answer per URL, whatever the Accept header:
      // this 404 must not be served to the next visitors of the page.
      $this->pageCacheKillSwitch?->trigger();
      return TRUE;
    }
    $segment = $this->firstSegment($request->getPathInfo());
    $prefixes = [...self::NOT_FOUND_KEPT_PREFIXES, $this->jsonApiPrefix()];
    return str_starts_with($segment, '_') || in_array($segment, $prefixes, TRUE);
  }

  /**
   * Whether the request asks for JSON rather than HTML.
   *
   * The preferred type of the Accept header is a JSON one and the header
   * does not list text/html. A browser lists text/html; a client without
   * preference (any type, or no header) gets the page.
   */
  protected function asksForJson(Request $request): bool {
    $types = $request->getAcceptableContentTypes();
    return $types && in_array($types[0], self::JSON_TYPES, TRUE) && !in_array('text/html', $types, TRUE);
  }

  /**
   * The first segment of the path, after the language prefix if any.
   */
  protected function firstSegment(string $path): string {
    $segments = explode('/', trim($path, '/'));
    if (count($segments) > 1 && in_array($segments[0], $this->languagePrefixes(), TRUE)) {
      array_shift($segments);
    }
    return $segments[0];
  }

  /**
   * The path prefix of JSON:API on the site.
   *
   * Set by jsonapi_extras (path_prefix), "jsonapi" by default.
   */
  protected function jsonApiPrefix(): string {
    return trim((string) ($this->configFactory->get('jsonapi_extras.settings')->get('path_prefix') ?: 'jsonapi'), '/');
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
   * Whether the request is a page of the back office.
   *
   * An administration route (option "_admin_route"), a route the back office
   * shows itself, or a path under a back-office prefix. These pages stay on
   * the back office, also on the media domain or on an "api." domain.
   */
  protected function isBackOfficePage(Request $request): bool {
    $route = $request->attributes->get(RouteObjectInterface::ROUTE_OBJECT);
    if ($route && $route->getOption('_admin_route')) {
      return TRUE;
    }
    $route_name = $request->attributes->get(RouteObjectInterface::ROUTE_NAME);
    if (in_array($route_name, self::BACKOFFICE_ROUTES, TRUE)) {
      return TRUE;
    }
    $segment = $this->firstSegment($request->getPathInfo());
    return str_starts_with($segment, '_') || in_array($segment, self::BACKOFFICE_PREFIXES, TRUE);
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
