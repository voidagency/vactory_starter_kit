<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\Core\PageCache\RequestPolicy\NoSessionOpen;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Back end HTML pages go to the front, cached or not.
 *
 * With BASE_FRONTEND_URL, the "not found" page of the back end redirects to
 * the same path on the front. The redirect was sent by send() from
 * hook_preprocess_page(): the first request got a 302, the page cache kept the
 * 404 page, and the next requests got the 404 (Redmine #72273). The requests
 * go through the HTTP kernel, as an anonymous visitor. The redirect is the
 * response itself: what a cache keeps is the redirect. The page cache is
 * allowed on the command line here (core refuses it there), so that a second
 * request is served from it.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class FrontendRedirectTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   *
   * Config installed with vactory_decoupled whose keys have no schema.
   */
  protected static $configSchemaCheckerExclusions = [
    // Listed in vactory_core/tests/fixtures/shipped-config-missing-schema.txt
    // (Redmine #71770).
    'core.entity_form_display.block_content.vactory_banner.default',
    'core.entity_form_display.paragraph.vactory_component.default',
    'core.entity_form_display.paragraph.vactory_paragraph_block.default',
    'core.entity_form_display.paragraph.vactory_paragraph_multi_template.default',
    'core.entity_form_display.paragraph.views_reference.default',
    'core.entity_view_display.media.audio.default',
    'core.entity_view_display.media.video.default',
    'field.field.block_content.vactory_block_component.field_dynamic_block_components',
    'field.field.paragraph.vactory_component.field_vactory_component',
    'field.field.paragraph.vactory_paragraph_tab.field_tab_templates',
    'vactory_decoupled_breadcrumb.settings',
    'vactory_dynamic_field.settings',
    // Open Graph tags: their schema comes with metatag_open_graph, not
    // installed here.
    'metatag.metatag_defaults.node',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. Not cached here.
    if ($container->hasDefinition('cache.jsonapi_resource_types')) {
      $container->register('cache.jsonapi_resource_types', NullBackend::class)
        ->addArgument('jsonapi_resource_types');
    }
    // The page cache of core refuses the requests of the command line: here,
    // only an open session prevents it, as for a visitor.
    $container->getDefinition('page_cache_request_policy')
      ->setClass(ChainRequestPolicy::class)
      ->setArguments([]);
    $container->register('vactory_decoupled_test.no_session_open', NoSessionOpen::class)
      ->addArgument(new Reference('session_configuration'))
      ->addTag('page_cache_request_policy');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      // Same install as JsonapiSettingsInstallTest, which needs Drupal 11.1+.
      $this->markTestSkipped('Drupal 11.1+ only: grouped module install.');
    }
    $this->installConfig(['system', 'user']);
    $this->container->get('module_installer')->install([
      'decoupled_router',
      'simple_oauth',
      'simple_oauth_password_grant',
      'vactory_api_key_auth',
      'media',
      // Declared by vactory_paragraphs (Redmine #72292), listed before it as
      // a site install does.
      'viewsreference',
      'vactory_paragraphs',
      'social_auth',
      'vactory_decoupled_breadcrumb',
      'user_registrationpassword',
      'ultimate_cron',
      'vactory_dynamic_field_dummy',
      'captcha',
      'editor',
      'file_entity',
      'shortcut',
      'vactory_decoupled_frontend_redirect_test',
    ]);
    $this->container->get('module_installer')->install(['jsonapi', 'jsonapi_extras', 'vactory_decoupled']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.example.com');
  }

  /**
   * The "not found" page redirects to the front, every time.
   */
  public function testNotFoundRedirectsEveryTime(): void {
    foreach ([1, 2, 3] as $attempt) {
      $response = $this->request('/fr/page-without-route');
      $this->assertSame(302, $response->getStatusCode(), "Request $attempt.");
      $this->assertSame('https://front.example.com/fr/page-without-route', $response->headers->get('Location'), "Request $attempt.");
    }
  }

  /**
   * A missing file stays a 404 of the back end, never sent to the front.
   *
   * A front that relays the file paths to the back end (proxy that follows
   * the redirects) got the redirect to itself, relayed it again, and so on
   * without end, instead of the 404 (Redmine #72273). The public files
   * directory is the one of the site, not a fixed path; image styles are
   * served under it, private files under /system/files.
   */
  public function testMissingFilesAreNotRedirected(): void {
    $this->setSetting('file_public_path', 'sites/example.com/files');
    $this->setSetting('BASE_MEDIA_URL', 'https://media.example.com');
    // Image styles and their route, under the public files directory.
    $this->container->get('module_installer')->install(['image']);
    $this->assertNotNull($this->container->get('entity_type.manager')->getStorage('image_style')->load('large'));
    $requests = [
      ['/sites/example.com/files/document.pdf'],
      ['/sites/example.com/files/2026-12/document.pdf'],
      ['/sites/example.com/files/styles/large/public/photo.jpg'],
      ['/system/files/document.pdf'],
      ['/sites/example.com/files/document.pdf', 'media.example.com'],
    ];
    $answers = [];
    foreach ($requests as $request) {
      $response = $this->request(...$request);
      $answers[implode(' on ', $request)] = trim($response->getStatusCode() . ' ' . $response->headers->get('Location'));
    }
    $this->assertSame(array_fill_keys(array_keys($answers), '404'), $answers);
    // A page still goes to the front, also one whose path looks like a file
    // directory of another site.
    foreach (['/fr/page-without-route', '/sites/default/files-guide'] as $path) {
      $response = $this->request($path);
      $this->assertSame(302, $response->getStatusCode(), $path);
      $this->assertSame('https://front.example.com' . $path, $response->headers->get('Location'), $path);
    }
  }

  /**
   * A missing path with a file extension stays a 404 of the back end.
   *
   * A front relays such paths to the back end (sitemaps, robots, files) with
   * a proxy that follows the redirects: the redirect to the same path of the
   * front came back to the proxy, again and again (Redmine #72273). Only the
   * extensions of page aliases (.html, .htm) still go to the front.
   */
  public function testPathsWithFileExtensionAreNotRedirected(): void {
    $answers = [];
    foreach (['/zz-inconnu-sitemap.xml', '/robots-x.txt', '/a/b.json', '/fr/document.PDF', '/fr/sitemap.xml'] as $path) {
      $response = $this->request($path);
      $answers[$path] = trim($response->getStatusCode() . ' ' . $response->headers->get('Location'));
    }
    $this->assertSame(array_fill_keys(array_keys($answers), '404'), $answers);
    foreach (['/page-inconnue', '/page.html', '/fr/page.htm', '/fr/v1.2'] as $path) {
      $response = $this->request($path);
      $this->assertSame(302, $response->getStatusCode(), $path);
      $this->assertSame('https://front.example.com' . $path, $response->headers->get('Location'), $path);
    }
  }

  /**
   * A missing file after a language prefix stays a 404 of the back end.
   *
   * The paths without an extension show that the language prefix is covered
   * by itself, not by the extension.
   */
  public function testMissingFilesAfterLanguagePrefixAreNotRedirected(): void {
    $this->setSetting('file_public_path', 'sites/default/files');
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $this->assertSame('fr', $this->config('language.negotiation')->get('url.prefixes.fr'));
    $answers = [];
    $paths = [
      '/fr/system/files/x.pdf',
      '/fr/sites/default/files/x.pdf',
      '/fr/system/files/document',
      '/fr/sites/default/files/2026-12/document',
    ];
    foreach ($paths as $path) {
      $response = $this->request($path);
      $answers[$path] = trim($response->getStatusCode() . ' ' . $response->headers->get('Location'));
    }
    $this->assertSame(array_fill_keys(array_keys($answers), '404'), $answers);
    // A page with the language prefix still goes to the front, also one whose
    // first segment is not a language.
    foreach (['/fr/page-inconnue', '/xx/system/files-guide'] as $path) {
      $response = $this->request($path);
      $this->assertSame(302, $response->getStatusCode(), $path);
      $this->assertSame('https://front.example.com' . $path, $response->headers->get('Location'), $path);
    }
  }

  /**
   * The page cache keeps the redirect, not the "not found" page.
   *
   * Before, the first request got the redirect sent during rendering, and the
   * page cache served the 404 page to the next ones.
   */
  public function testPageCacheKeepsTheRedirect(): void {
    $this->container->get('module_installer')->install(['page_cache']);
    // The messages of the module installs turned the page cache off for this
    // request: a visitor starts without them.
    $this->container->get('messenger')->deleteAll();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $redirect = ['302', 'https://front.example.com/fr/page-without-route'];
    $this->assertSame([
      ['MISS', ...$redirect],
      ['HIT', ...$redirect],
    ], [
      $this->pageCacheAnswer('/fr/page-without-route'),
      $this->pageCacheAnswer('/fr/page-without-route'),
    ]);
    $redirect = ['302', 'https://front.example.com/not-found'];
    $this->assertSame([
      ['MISS', ...$redirect],
      ['HIT', ...$redirect],
    ], [
      $this->pageCacheAnswer('/front-page', 'api.example.com'),
      $this->pageCacheAnswer('/front-page', 'api.example.com'),
    ]);
    // The page of the main domain is not the cached redirect.
    $this->assertSame(200, $this->request('/front-page')->getStatusCode());
  }

  /**
   * An HTML page on an "api." domain redirects to the front, every time.
   */
  public function testApiDomainRedirectsEveryTime(): void {
    foreach ([1, 2] as $attempt) {
      $response = $this->request('/front-page', 'api.example.com');
      $this->assertSame(302, $response->getStatusCode(), "Request $attempt.");
      $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'), "Request $attempt.");
      $this->assertContains('url.site', $response->getCacheableMetadata()->getCacheContexts());
    }
    // Another domain gets the page.
    $this->assertSame(200, $this->request('/front-page')->getStatusCode());
  }

  /**
   * An HTML page on the media domain redirects to the front, by default.
   */
  public function testMediaDomainRedirectsByDefault(): void {
    $this->setSetting('BASE_MEDIA_URL', 'https://media.example.com');
    $this->assertTrue($this->config('vactory_decoupled.settings')->get('redirect_media_domain'));
    foreach ([1, 2] as $attempt) {
      $response = $this->request('/front-page', 'media.example.com');
      $this->assertSame(302, $response->getStatusCode(), "Request $attempt.");
      $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'), "Request $attempt.");
      $this->assertContains('config:vactory_decoupled.settings', $response->getCacheableMetadata()->getCacheTags());
    }
  }

  /**
   * The pages of the back office stay on the media domain.
   *
   * A site whose back office is served on the host of BASE_MEDIA_URL keeps
   * its pages: they are not sent to the "not found" page of the front
   * (Redmine #73583).
   */
  public function testBackOfficePagesStayOnMediaDomain(): void {
    $this->setSetting('BASE_MEDIA_URL', 'https://bo.example.com');
    foreach (['/user/login', '/user/password', '/user/register'] as $path) {
      $response = $this->request($path, 'bo.example.com');
      $this->assertSame(200, $response->getStatusCode(), $path);
      $this->assertNull($response->headers->get('Location'), $path);
    }
    // A page that is not of the back office still goes to the front.
    $response = $this->request('/front-page', 'bo.example.com');
    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'));
    $this->setCurrentUser($this->createUser(['access administration pages']));
    $response = $this->request('/admin', 'bo.example.com');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->headers->get('Location'));
  }

  /**
   * The pages of the back office stay on an "api." domain.
   *
   * A site whose back office is served on an "api." domain keeps its pages:
   * they are not sent to the "not found" page of the front (Redmine #73583).
   */
  public function testBackOfficePagesStayOnApiDomain(): void {
    foreach (['/user/login', '/user/password', '/user/register'] as $path) {
      $response = $this->request($path, 'api.example.com');
      $this->assertSame(200, $response->getStatusCode(), $path);
      $this->assertNull($response->headers->get('Location'), $path);
    }
    // A page that is not of the back office still goes to the front.
    $response = $this->request('/front-page', 'api.example.com');
    $this->assertSame(302, $response->getStatusCode());
    $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'));
    $this->setCurrentUser($this->createUser(['access administration pages']));
    $response = $this->request('/admin', 'api.example.com');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->headers->get('Location'));
  }

  /**
   * A site turns the media domain redirect off: the page is served.
   *
   * The "api." domain and the "not found" page still redirect.
   */
  public function testMediaDomainRedirectOff(): void {
    $this->setSetting('BASE_MEDIA_URL', 'https://media.example.com');
    $this->config('vactory_decoupled.settings')->set('redirect_media_domain', FALSE)->save();

    $response = $this->request('/front-page', 'media.example.com');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->headers->get('Location'));
    // Turned on again, the cached page goes.
    $this->assertContains('config:vactory_decoupled.settings', $response->getCacheableMetadata()->getCacheTags());

    $this->assertSame(302, $this->request('/front-page', 'api.example.com')->getStatusCode());
    $this->assertSame(302, $this->request('/fr/page-without-route', 'media.example.com')->getStatusCode());
  }

  /**
   * The update turns the redirect on where the key is missing, keeps a value.
   */
  public function testUpdateSetsMediaDomainRedirect(): void {
    $this->container->get('module_handler')->loadInclude('vactory_decoupled', 'install');
    $config = $this->config('vactory_decoupled.settings');

    $config->clear('redirect_media_domain')->save();
    vactory_decoupled_update_10205();
    $this->assertTrue($this->config('vactory_decoupled.settings')->get('redirect_media_domain'));

    $config->set('redirect_media_domain', FALSE)->save();
    vactory_decoupled_update_10205();
    $this->assertFalse($this->config('vactory_decoupled.settings')->get('redirect_media_domain'));
  }

  /**
   * The paths of the API, OAuth, administration and technical routes stay 404.
   *
   * Only the HTML pages asked by a visitor go to the front. A client of the
   * API, or the proxy of a front, asking a missing path of these routes got a
   * redirect to the front instead of the 404 (Redmine #72273). Also after a
   * language prefix, and for the JSON:API prefix of the site.
   */
  public function testTechnicalPathsAreNotRedirected(): void {
    $this->enableLanguagePrefixes();
    // The default prefix of JSON:API, then the one of the site.
    foreach (['/jsonapi/absent', '/fr/jsonapi/absent'] as $path) {
      $response = $this->request($path, accept: 'text/html');
      $this->assertSame([404, NULL], [$response->getStatusCode(), $response->headers->get('Location')], $path);
    }
    $this->config('jsonapi_extras.settings')->set('path_prefix', 'custom-api')->save();
    $paths = [
      '/en/api/absent',
      '/en/_absent',
      '/oauth/absent',
      '/api/absent',
      '/api',
      '/fr/admin/absent',
      '/admin/absent',
      '/en/user/absent',
      '/custom-api/absent',
      '/fr/custom-api/absent',
      '/_menus/absent',
      '/session/absent',
      '/system/absent',
      '/batch/absent',
    ];
    $answers = [];
    foreach ($paths as $path) {
      $response = $this->request($path, accept: 'text/html');
      $answers[$path] = trim($response->getStatusCode() . ' ' . $response->headers->get('Location'));
    }
    $this->assertSame(array_fill_keys($paths, '404'), $answers);
    // Pages still go to the front, also those whose first segment only
    // starts like an excluded one.
    foreach (['/page-inconnue', '/fr/page-inconnue', '/apiculture', '/fr/administration', '/en/users-guide'] as $path) {
      $response = $this->request($path, accept: 'text/html');
      $this->assertSame(302, $response->getStatusCode(), $path);
      $this->assertSame('https://front.example.com' . $path, $response->headers->get('Location'), $path);
    }
  }

  /**
   * Only GET and HEAD requests go to the front.
   *
   * A form or an API client that posts to a missing path gets the 404.
   */
  public function testOnlyGetAndHeadAreRedirected(): void {
    foreach (['POST', 'PUT', 'DELETE', 'PATCH'] as $method) {
      $response = $this->request('/page-inconnue', method: $method, accept: 'text/html');
      $this->assertSame(404, $response->getStatusCode(), $method);
      $this->assertNull($response->headers->get('Location'), $method);
    }
    foreach (['GET', 'HEAD'] as $method) {
      $response = $this->request('/page-inconnue', method: $method, accept: 'text/html');
      $this->assertSame(302, $response->getStatusCode(), $method);
      $this->assertSame('https://front.example.com/page-inconnue', $response->headers->get('Location'), $method);
    }
  }

  /**
   * A request that asks for JSON, not HTML, gets the 404.
   */
  public function testJsonRequestsAreNotRedirected(): void {
    $json = [
      'application/json',
      'application/vnd.api+json',
      'application/json, */*;q=0.8',
      'application/vnd.api+json, application/json',
    ];
    foreach ($json as $accept) {
      $response = $this->request('/page-inconnue', accept: $accept);
      $this->assertSame(404, $response->getStatusCode(), $accept);
      $this->assertNull($response->headers->get('Location'), $accept);
    }
    // A browser, a client without preference, or one that accepts HTML too.
    $html = [
      'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
      '*/*',
      NULL,
      'application/json, text/html',
    ];
    foreach ($html as $accept) {
      $response = $this->request('/page-inconnue', accept: $accept);
      $this->assertSame(302, $response->getStatusCode(), (string) $accept);
    }
  }

  /**
   * The 404 answered to a JSON request is not kept by the page cache.
   *
   * The page cache keeps one answer per URL, whatever the Accept header: the
   * next visitor of the page would get the 404 instead of the redirect.
   */
  public function testPageCacheDoesNotKeepTheJsonNotFound(): void {
    $this->container->get('module_installer')->install(['page_cache']);
    $this->container->get('messenger')->deleteAll();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $this->assertSame(['UNCACHEABLE (response policy)', '404', ''], $this->pageCacheAnswer('/page-inconnue', accept: 'application/json'));
    // The kill switch holds for one request: the next one, in a new process
    // on a site, starts without it.
    (fn() => $this->kill = FALSE)->call($this->container->get('page_cache_kill_switch'));
    $this->assertSame(['MISS', '302', 'https://front.example.com/page-inconnue'], $this->pageCacheAnswer('/page-inconnue'));
  }

  /**
   * A front URL that ends with "/" gives a single slash before the path.
   *
   * "https://front.example.com/" gave "https://front.example.com//fr/x".
   */
  public function testFrontUrlWithTrailingSlash(): void {
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.example.com/');
    $response = $this->request('/fr/page-without-route');
    $this->assertSame('https://front.example.com/fr/page-without-route', $response->headers->get('Location'));
    $response = $this->request('/front-page', 'api.example.com');
    $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'));
  }

  /**
   * Turns on the language prefixes: en and fr.
   */
  protected function enableLanguagePrefixes(): void {
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('language.negotiation')->set('url.prefixes.en', 'en')->save();
    $this->container->get('kernel')->rebuildContainer();
    $this->container = \Drupal::getContainer();
    $prefixes = $this->config('language.negotiation')->get('url.prefixes');
    $this->assertSame(['en', 'fr'], [$prefixes['en'], $prefixes['fr']]);
  }

  /**
   * Forgets the cache ID of the page cache, kept from its first request.
   *
   * Each request of a site has its own.
   */
  protected function resetPageCacheId(): void {
    if ($this->container->has('http_middleware.page_cache')) {
      (fn() => $this->cid = NULL)->call($this->container->get('http_middleware.page_cache'));
    }
  }

  /**
   * Page cache header, status and location of the answer to a request.
   */
  protected function pageCacheAnswer(string $path, string $host = 'localhost', ?string $accept = NULL): array {
    $response = $this->request($path, $host, accept: $accept);
    return [
      (string) $response->headers->get('X-Drupal-Cache'),
      (string) $response->getStatusCode(),
      (string) $response->headers->get('Location'),
    ];
  }

  /**
   * Sends a request through the HTTP kernel, GET by default.
   */
  protected function request(string $path, string $host = 'localhost', string $method = 'GET', ?string $accept = NULL): Response {
    $request = Request::create('http://' . $host . $path, $method);
    if ($accept !== NULL) {
      $request->headers->set('Accept', $accept);
    }
    else {
      $request->headers->remove('Accept');
    }
    $this->resetPageCacheId();
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('http_kernel')->terminate($request, $response);
    return $response;
  }

}
