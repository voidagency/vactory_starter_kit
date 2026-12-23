<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\contact\Entity\ContactForm;
use Drupal\Core\Cache\Cache;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\entity_test\Entity\EntityTestRevPub;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\redirect\Entity\Redirect;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/router answers every path without a server error.
 *
 * Invalid input, a loop of redirects, a page entity type without status or
 * without JSON:API resource, and missing system routes (Redmine #71455).
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_router\Controller\PathTranslator
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class PathTranslatorErrorsTest extends KernelTestBase {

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
    'entity_test',
    'contact',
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
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('entity_test_revpub');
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
   */
  protected function translate(string $path): Response {
    $request = Request::create('/api/router', 'GET', ['path' => $path, '_format' => 'json']);
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Asserts the answer is the error page with the given status.
   */
  protected function assertErrorPage(Response $response, int $status): array {
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertIsArray($data);
    $this->assertSame($status, $data['status']);
    $this->assertSame($this->errorPage->uuid(), $data['entity']['uuid']);
    $this->assertSame(['_route' => 'error_page'], $data['system']);
    return $data;
  }

  /**
   * Adds an entity type to the list of the page entity types.
   */
  protected function addPageEntityType(string $entity_type_id): void {
    $config = $this->config('vactory_decoupled_router.settings');
    $config->set('page_entity_types', [...$config->get('page_entity_types'), $entity_type_id])->save();
  }

  /**
   * A path in invalid UTF-8 is not a path of the site: the error page.
   *
   * The invalid character is replaced in the message, encoded in JSON.
   */
  public function testInvalidUtf8Path(): void {
    $data = $this->assertErrorPage($this->translate("/\xff"), 404);
    $this->assertSame('No route found for /?', $data['message']);
  }

  /**
   * A loop of redirects is not followed: the path is resolved as is.
   */
  public function testRedirectLoop(): void {
    foreach (['loop-a' => 'loop-b', 'loop-b' => 'loop-a'] as $source => $target) {
      Redirect::create([
        'redirect_source' => $source,
        'redirect_redirect' => 'internal:/' . $target,
        'status_code' => 301,
        'language' => 'und',
      ])->save();
    }
    $data = $this->assertErrorPage($this->translate('/loop-a'), 404);
    $this->assertArrayNotHasKey('redirect', $data);
  }

  /**
   * A page entity type without status key: its entity is a page.
   *
   * Without any publication state, the entity is served when the user can
   * see it.
   */
  public function testPageEntityTypeWithoutStatus(): void {
    $this->addPageEntityType('entity_test');
    $this->assertFalse($this->container->get('entity_type.manager')->getDefinition('entity_test')->hasKey('status'));
    $entity = EntityTest::create(['name' => 'No status']);
    $entity->save();
    $anonymous = $this->container->get('entity_type.manager')->getStorage('user_role')->load('anonymous');
    $anonymous->grantPermission('view test entity')->save();

    $response = $this->translate('/entity_test/' . $entity->id());
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $data = json_decode((string) $response->getContent(), TRUE);
    $this->assertSame(200, $data['status']);
    $this->assertSame($entity->uuid(), $data['entity']['uuid']);
    $this->assertSame('entity_test--entity_test', $data['jsonapi']['resourceName']);
  }

  /**
   * A config entity of the page entity types: its status and view access.
   *
   * Before, its status was read as a field: always unpublished, never served.
   */
  public function testConfigEntityPage(): void {
    $this->addPageEntityType('contact_form');
    $form = ContactForm::create([
      'id' => 'feedback',
      'label' => 'Feedback',
      'recipients' => ['site@example.com'],
    ]);
    $form->save();
    $path = '/contact/feedback';

    // Without the permission to see it: the anonymous user goes to the login.
    $data = json_decode((string) $this->translate($path)->getContent(), TRUE);
    $this->assertSame('/en/account/login', $data['redirect'][0]['to'] ?? NULL);

    $anonymous = $this->container->get('entity_type.manager')->getStorage('user_role')->load('anonymous');
    $anonymous->grantPermission('access site-wide contact form')->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('contact_form')->resetCache();
    $data = json_decode((string) $this->translate($path)->getContent(), TRUE);
    $this->assertSame(200, $data['status']);
    $this->assertSame($form->uuid(), $data['entity']['uuid']);
    $this->assertArrayNotHasKey('redirect', $data);

    // Disabled: no page.
    $form->disable()->save();
    $this->assertErrorPage($this->translate($path), 404);
  }

  /**
   * A page entity type without JSON:API resource: no page, the error page.
   */
  public function testPageEntityTypeWithoutJsonApiResource(): void {
    $this->addPageEntityType('entity_test_revpub');
    $this->container->get('state')->set('jsonapi_test_resource_type_builder.disabled_resource_types', ['entity_test_revpub--entity_test_revpub']);
    Cache::invalidateTags(['jsonapi_resource_types']);
    $this->container->get('router.builder')->rebuild();
    $entity = EntityTestRevPub::create(['name' => 'No resource']);
    $entity->setPublished()->save();
    $path = '/entity_test_revpub/manage/' . $entity->id();

    $data = $this->assertErrorPage($this->translate($path), 404);
    $this->assertSame('No decoupled page for ' . $path, $data['message']);
  }

  /**
   * Without the error_page system route: an HTTP 404, not a server error.
   */
  public function testMissingErrorPageRoute(): void {
    Route::load('error_page')->delete();
    $response = $this->translate('/unknown');
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * The error page unpublished: an HTTP 404, not a server error.
   */
  public function testUnpublishedErrorPage(): void {
    $this->errorPage->setUnpublished()->save();
    $response = $this->translate('/unknown');
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * The error page out of the router: an HTTP 404, not a server error.
   */
  public function testErrorPageWithoutRoute(): void {
    $route = Route::load('error_page');
    $route->set('path', '/missing-error-page')->save();
    $response = $this->translate('/unknown');
    $this->assertSame(404, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Without the account_login system route: the error page with a 403.
   *
   * An anonymous user who cannot see the page is not redirected.
   */
  public function testMissingLoginRoute(): void {
    Route::load('account_login')->delete();
    $this->addPageEntityType('entity_test_revpub');
    $entity = EntityTestRevPub::create(['name' => 'Private']);
    $entity->setPublished()->save();

    $data = $this->assertErrorPage($this->translate('/entity_test_revpub/manage/' . $entity->id()), 403);
    $this->assertArrayNotHasKey('redirect', $data);
  }

}
