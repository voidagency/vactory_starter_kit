<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\PageCache\ChainRequestPolicy;
use Drupal\Core\PageCache\RequestPolicy\NoSessionOpen;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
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
      $this->pageCacheAnswer('/user/password', 'api.example.com'),
      $this->pageCacheAnswer('/user/password', 'api.example.com'),
    ]);
    // The page of the main domain is not the cached redirect.
    $this->assertSame(200, $this->request('/user/password')->getStatusCode());
  }

  /**
   * An HTML page on an "api." domain redirects to the front, every time.
   */
  public function testApiDomainRedirectsEveryTime(): void {
    foreach ([1, 2] as $attempt) {
      $response = $this->request('/user/password', 'api.example.com');
      $this->assertSame(302, $response->getStatusCode(), "Request $attempt.");
      $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'), "Request $attempt.");
      $this->assertContains('url.site', $response->getCacheableMetadata()->getCacheContexts());
    }
    // Another domain gets the page.
    $this->assertSame(200, $this->request('/user/password')->getStatusCode());
  }

  /**
   * An HTML page on the media domain redirects to the front, by default.
   */
  public function testMediaDomainRedirectsByDefault(): void {
    $this->setSetting('BASE_MEDIA_URL', 'https://media.example.com');
    $this->assertTrue($this->config('vactory_decoupled.settings')->get('redirect_media_domain'));
    foreach ([1, 2] as $attempt) {
      $response = $this->request('/user/password', 'media.example.com');
      $this->assertSame(302, $response->getStatusCode(), "Request $attempt.");
      $this->assertSame('https://front.example.com/not-found', $response->headers->get('Location'), "Request $attempt.");
      $this->assertContains('config:vactory_decoupled.settings', $response->getCacheableMetadata()->getCacheTags());
    }
  }

  /**
   * A site turns the media domain redirect off: the page is served.
   *
   * The "api." domain and the "not found" page still redirect.
   */
  public function testMediaDomainRedirectOff(): void {
    $this->setSetting('BASE_MEDIA_URL', 'https://media.example.com');
    $this->config('vactory_decoupled.settings')->set('redirect_media_domain', FALSE)->save();

    $response = $this->request('/user/password', 'media.example.com');
    $this->assertSame(200, $response->getStatusCode());
    $this->assertNull($response->headers->get('Location'));
    // Turned on again, the cached page goes.
    $this->assertContains('config:vactory_decoupled.settings', $response->getCacheableMetadata()->getCacheTags());

    $this->assertSame(302, $this->request('/user/password', 'api.example.com')->getStatusCode());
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
   * Page cache header, status and location of the answer to a request.
   */
  protected function pageCacheAnswer(string $path, string $host = 'localhost'): array {
    $response = $this->request($path, $host);
    return [
      (string) $response->headers->get('X-Drupal-Cache'),
      (string) $response->getStatusCode(),
      (string) $response->headers->get('Location'),
    ];
  }

  /**
   * Sends a GET request through the HTTP kernel.
   */
  protected function request(string $path, string $host = 'localhost'): Response {
    $request = Request::create('http://' . $host . $path);
    if ($this->container->has('http_middleware.page_cache')) {
      // The page cache keeps the cache ID of its first request: each request
      // of a site has its own.
      (fn() => $this->cid = NULL)->call($this->container->get('http_middleware.page_cache'));
    }
    $response = $this->container->get('http_kernel')->handle($request);
    $this->container->get('http_kernel')->terminate($request, $response);
    return $response;
  }

}
