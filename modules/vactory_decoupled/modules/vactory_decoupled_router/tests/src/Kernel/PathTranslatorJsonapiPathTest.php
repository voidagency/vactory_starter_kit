<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Relative jsonapi.path of /api/router and deprecation of jsonapi.individual.
 *
 * The answer gives the JSON:API resource of the resolved content as an
 * absolute URL (jsonapi.individual, whose host is the one of the request) and,
 * next to it, as a relative path (jsonapi.path, no scheme nor host). The
 * absolute URL is deprecated: the front prefixes the relative path with its
 * DRUPAL_BASE_URL (Redmine #73584).
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_router\Controller\PathTranslator
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class PathTranslatorJsonapiPathTest extends KernelTestBase {

  /**
   * Deprecation raised when the answer carries the absolute URL.
   */
  const DEPRECATION = 'The absolute jsonapi.individual URL of the /api/router answer is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use the relative jsonapi.path, prefixed by the front DRUPAL_BASE_URL. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'file',
    'link',
    'path',
    'path_alias',
    'redirect',
    'serialization',
    'jsonapi',
    'jsonapi_test_resource_type_building',
    'vactory_decoupled_router',
  ];

  /**
   * The error page.
   *
   * @var \Drupal\node\NodeInterface
   */
  protected $errorPage;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The controller reads a constant of vactory_decoupled, not installed
    // here for its many dependencies.
    $this->classLoader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 5) . '/src');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'vactory_decoupled_router']);
    // The requests are anonymous.
    $anonymous = $this->container->get('entity_type.manager')->getStorage('user_role')->load('anonymous');
    $anonymous->grantPermission('access content')->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->errorPage = Node::create(['type' => 'page', 'title' => 'Not found', 'status' => 1]);
    $this->errorPage->save();
    $login_page = Node::create(['type' => 'page', 'title' => 'Login', 'status' => 1]);
    $login_page->save();
    Route::create([
      'id' => 'error_page',
      'label' => 'Error page',
      'path' => '/node/' . $this->errorPage->id(),
      'alias' => '/error',
    ])->save();
    Route::create([
      'id' => 'account_login',
      'label' => 'Login',
      'path' => '/node/' . $login_page->id(),
      'alias' => '/account/login',
    ])->save();
  }

  /**
   * Requests the router as the front does, through the HTTP kernel.
   *
   * @param string $path
   *   The path to translate.
   * @param string $host
   *   The host of the request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The router answer.
   */
  protected function translate(string $path, string $host = 'http://example.com'): Response {
    $request = Request::create($host . '/api/router', 'GET', ['path' => $path, '_format' => 'json']);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The decoded JSON of a router answer.
   *
   * @param string $path
   *   The path to translate.
   * @param string $host
   *   The host of the request.
   *
   * @return array
   *   The decoded JSON.
   */
  protected function translateData(string $path, string $host = 'http://example.com'): array {
    $response = $this->translate($path, $host);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($data, 'The router answers JSON.');
    return $data;
  }

  /**
   * A published page, resolved by its canonical path.
   *
   * @return \Drupal\node\Entity\Node
   *   The page.
   */
  protected function createPage(): Node {
    $node = Node::create(['type' => 'page', 'title' => 'A page', 'status' => 1]);
    $node->save();
    return $node;
  }

  /**
   * The relative path is the absolute URL without its scheme and host.
   */
  protected function assertRelativePath(array $data, string $suffix = ''): void {
    $this->assertArrayHasKey('path', $data['jsonapi']);
    $path = $data['jsonapi']['path'];
    $this->assertStringStartsWith('/', $path);
    $this->assertStringNotContainsString('://', $path, 'The relative path carries no scheme nor host.');
    $this->assertSame(
      preg_replace('#^https?://[^/]+#', '', $data['jsonapi']['individual']),
      $path,
      'The relative path is the absolute URL without its scheme and host.'
    );
    $this->assertStringEndsWith($suffix, $path);
  }

  /**
   * A resolved page gives the resource as a relative path and an absolute URL.
   *
   * @covers ::translate
   */
  public function testResolvedPageHasRelativePathAndAbsoluteUrl(): void {
    $node = $this->createPage();
    $data = $this->translateData('/node/' . $node->id());
    $this->assertSame(200, $data['status']);
    $this->assertSame($node->uuid(), $data['entity']['uuid']);

    $this->assertRelativePath($data, '/jsonapi/node/page/' . $node->uuid());
    $this->assertMatchesRegularExpression('#^https?://#', $data['jsonapi']['individual'], 'The individual URL is absolute.');
    $this->assertStringEndsWith('/jsonapi/node/page/' . $node->uuid(), parse_url($data['jsonapi']['individual'], PHP_URL_PATH));
  }

  /**
   * The absolute jsonapi.individual is deprecated: a warning is emitted.
   *
   * The warning announces the removal version (RELEASING.md).
   *
   * @covers ::translate
   */
  public function testAbsoluteIndividualIsDeprecated(): void {
    $this->expectUserDeprecationMessage(self::DEPRECATION);
    $node = $this->createPage();
    $data = $this->translateData('/node/' . $node->id());
    $this->assertSame($node->uuid(), $data['entity']['uuid']);
  }

  /**
   * An error page (404) also gives the resource as a relative path.
   *
   * @covers ::translate
   */
  public function testErrorPageHasRelativePath(): void {
    $data = $this->translateData('/unknown-path-' . $this->randomMachineName(8));
    $this->assertSame(404, $data['status']);
    $this->assertSame($this->errorPage->uuid(), $data['entity']['uuid']);

    $this->assertRelativePath($data, '?routerStatus=404');
    $this->assertMatchesRegularExpression('#^https?://#', $data['jsonapi']['individual'], 'The individual URL is absolute.');
  }

  /**
   * The relative path is the same whatever the host of the request.
   *
   * @covers ::translate
   */
  public function testRelativePathIsHostIndependent(): void {
    $node = $this->createPage();
    $path = '/node/' . $node->id();
    $first = $this->translateData($path, 'http://example.com');
    $second = $this->translateData($path, 'http://internal.example.org');

    $this->assertSame($first['jsonapi']['path'], $second['jsonapi']['path'], 'The relative path is the same for both hosts.');
    $this->assertStringStartsWith('/', $first['jsonapi']['path']);
    $this->assertStringNotContainsString('://', $first['jsonapi']['path']);
    $this->assertSame('example.com', parse_url($first['jsonapi']['individual'], PHP_URL_HOST));
    $this->assertSame('internal.example.org', parse_url($second['jsonapi']['individual'], PHP_URL_HOST));
  }

  /**
   * The front builds the JSON:API URL from jsonapi.path, not individual.
   *
   * The path prefixed by the base URL of the front (DRUPAL_BASE_URL) serves
   * the JSON:API resource of the node.
   *
   * @covers ::translate
   */
  public function testFrontClientBuildsJsonapiUrlFromRelativePath(): void {
    $node = $this->createPage();
    $data = $this->translateData('/node/' . $node->id());
    $path = $data['jsonapi']['path'];
    $this->assertStringStartsWith('/', $path);

    // The front prefixes the relative path with its DRUPAL_BASE_URL.
    $request = Request::create('http://front.example.com' . $path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/vnd.api+json']);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $jsonapi = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($jsonapi);
    $this->assertSame($node->uuid(), $jsonapi['data']['id'] ?? NULL);
  }

}
