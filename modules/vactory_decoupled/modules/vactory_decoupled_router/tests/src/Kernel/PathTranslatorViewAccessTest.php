<?php

namespace Drupal\Tests\vactory_decoupled_router\Kernel;

use Drupal\contact\Entity\ContactForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\vactory_decoupled_router\Entity\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * GET /api/router for a page the visitor may not view.
 *
 * An anonymous visitor only gets the redirect to the login page, without the
 * data of the page; a logged-in account gets the error page with a 403
 * (Redmine #71454).
 *
 * Through the HTTP kernel, as the front requests it: the anonymous visitor
 * has the permission of the route ("access content") but no node grant on the
 * page.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled_router\Controller\PathTranslator
 * @group vactory_decoupled_router
 */
#[RunTestsInSeparateProcesses]
class PathTranslatorViewAccessTest extends KernelTestBase {

  use UserCreationTrait;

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
    'node_access_test',
    'file',
    'image',
    'options',
    'datetime',
    'link',
    'path',
    'path_alias',
    'redirect',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'entity_test',
    'contact',
    'consumers',
    'simple_oauth',
    'metatag',
    'simplify_menu',
    'token',
    'twig_tweak',
    'block',
    'block_content',
    'vactory_core',
    'vactory_dynamic_field',
    'vactory_decoupled',
    'vactory_decoupled_router',
  ];

  /**
   * The error page.
   */
  protected NodeInterface $errorPage;

  /**
   * A published page only the accounts with "node test view" may view.
   */
  protected NodeInterface $page;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('redirect');
    $this->installEntitySchema('entity_test');
    $this->installEntitySchema('consumer');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter', 'vactory_decoupled_router']);
    // The first account skips every access check; it owns the pages, out of
    // the author grant of the anonymous visitor (uid 0).
    $owner = $this->createUser([], 'owner');
    // The permission of the route: the visitor may call the router.
    Role::load('anonymous')
      ->grantPermission('access content')
      ->save();
    Role::load('authenticated')
      ->grantPermission('access content')
      ->save();

    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    $this->errorPage = $this->createPage('Not found', '/error-page', $owner->id());
    $login_page = $this->createPage('Log in', '/login-page', $owner->id());
    $this->page = $this->createPage('Members only page', '/members-only', $owner->id());
    $routes = [
      'error_page' => [$this->errorPage, '/error'],
      'account_login' => [$login_page, '/account/login'],
    ];
    foreach ($routes as $id => [$node, $alias]) {
      Route::create([
        'id' => $id,
        'label' => $id,
        'path' => '/node/' . $node->id(),
        'alias' => $alias,
      ])->save();
    }
  }

  /**
   * Creates a published page, viewable with the "node test view" permission.
   */
  private function createPage(string $title, string $alias, int|string $uid): NodeInterface {
    $node = Node::create([
      'type' => 'page',
      'title' => $title,
      'status' => 1,
      'uid' => $uid,
      'path' => ['alias' => $alias],
    ]);
    $node->save();
    return $node;
  }

  /**
   * Adds an entity type to the list of the page entity types.
   */
  private function addPageEntityType(string $entity_type_id): void {
    $config = $this->config('vactory_decoupled_router.settings');
    $config->set('page_entity_types', [...$config->get('page_entity_types'), $entity_type_id])->save();
  }

  /**
   * Requests the router as the front does, through the HTTP kernel.
   */
  private function translate(string $path): Response {
    $request = Request::create('/api/router', 'GET', ['path' => $path, '_format' => 'json']);
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return $response;
  }

  /**
   * Asserts the answer is only the redirect of $path to the login page.
   *
   * Nothing of the entity: neither its type, label, IDs, JSON:API address,
   * nor, by /node/N, its alias.
   */
  private function assertOnlyLoginRedirect(Response $response, string $path, EntityInterface $entity): void {
    $this->assertSame([
      'status' => 200,
      'redirect' => [
        [
          'to' => '/en/account/login',
          'status' => 301,
          'from' => $path,
        ],
      ],
    ], json_decode((string) $response->getContent(), TRUE), $path);
    $content = (string) $response->getContent();
    foreach ([$entity->uuid(), $entity->label()] as $value) {
      $this->assertStringNotContainsString($value, $content, $path);
    }
  }

  /**
   * An anonymous visitor without access only gets the login redirect.
   *
   * By the alias and by /node/N: the alias of the page is not given either.
   */
  public function testAnonymousWithoutAccessGetsOnlyTheLoginRedirect(): void {
    foreach (['/members-only', '/node/' . $this->page->id()] as $path) {
      $response = $this->translate($path);
      $this->assertOnlyLoginRedirect($response, $path, $this->page);

      // The answer varies with the page and with the access to it.
      $cacheability = $response->getCacheableMetadata();
      $this->assertContains('node:' . $this->page->id(), $cacheability->getCacheTags(), $path);
      $this->assertContains('user.roles:anonymous', $cacheability->getCacheContexts(), $path);
      $this->assertContains('user.node_grants:view', $cacheability->getCacheContexts(), $path);
    }
  }

  /**
   * The same visitor, given access: the page, as before.
   */
  public function testAnonymousWithAccessGetsThePage(): void {
    Role::load('anonymous')->grantPermission('node test view')->save();
    $data = json_decode((string) $this->translate('/members-only')->getContent(), TRUE);
    $this->assertSame(200, $data['status']);
    $this->assertSame($this->page->uuid(), $data['entity']['uuid']);
    $this->assertSame('Members only page', $data['entity']['label']);
    $this->assertArrayHasKey('jsonapi', $data);
    $this->assertArrayNotHasKey('redirect', $data);
  }

  /**
   * A logged-in account without access gets the error page, as before.
   */
  public function testAccountWithoutAccessGetsTheErrorPage(): void {
    $this->setCurrentUser($this->createUser());
    foreach (['/members-only', '/node/' . $this->page->id()] as $path) {
      $data = json_decode((string) $this->translate($path)->getContent(), TRUE);
      $this->assertSame(403, $data['status'], $path);
      $this->assertSame("User is not allowed to view $path", $data['message']);
      $this->assertSame($this->errorPage->uuid(), $data['entity']['uuid']);
      $this->assertSame(['_route' => 'error_page'], $data['system']);
      $this->assertArrayNotHasKey('redirect', $data);
    }
  }

  /**
   * A logged-in account with access gets the page, as before.
   */
  public function testAccountWithAccessGetsThePage(): void {
    $this->setCurrentUser($this->createUser(['node test view']));
    $data = json_decode((string) $this->translate('/members-only')->getContent(), TRUE);
    $this->assertSame(200, $data['status']);
    $this->assertSame($this->page->uuid(), $data['entity']['uuid']);
    $this->assertSame('Members only page', $data['entity']['label']);
    $this->assertArrayHasKey('jsonapi', $data);
    $this->assertArrayNotHasKey('redirect', $data);

    // By /node/N: the redirect to the alias of the page.
    $path = '/node/' . $this->page->id();
    $data = json_decode((string) $this->translate($path)->getContent(), TRUE);
    $this->assertSame($this->page->uuid(), $data['entity']['uuid']);
    $this->assertSame('/members-only', $data['redirect'][0]['to']);
  }

  /**
   * The other page entity types: a content entity and a config entity.
   */
  public function testOtherEntityTypesWithoutAccess(): void {
    $this->addPageEntityType('entity_test');
    $this->addPageEntityType('contact_form');
    $entity = EntityTest::create(['name' => 'Members only entity']);
    $entity->save();
    $form = ContactForm::create([
      'id' => 'feedback',
      'label' => 'Members only form',
      'recipients' => ['site@example.com'],
    ]);
    $form->save();

    // Neither "view test entity" nor "access site-wide contact form".
    $path = '/entity_test/' . $entity->id();
    $response = $this->translate($path);
    $this->assertOnlyLoginRedirect($response, $path, $entity);
    $this->assertContains('entity_test:' . $entity->id(), $response->getCacheableMetadata()->getCacheTags());
    $response = $this->translate('/contact/feedback');
    $this->assertOnlyLoginRedirect($response, '/contact/feedback', $form);
    $this->assertContains('config:contact.form.feedback', $response->getCacheableMetadata()->getCacheTags());

    // With them: the entity.
    Role::load('anonymous')
      ->grantPermission('view test entity')
      ->grantPermission('access site-wide contact form')
      ->save();
    $this->container->get('entity_type.manager')->getAccessControlHandler('entity_test')->resetCache();
    $this->container->get('entity_type.manager')->getAccessControlHandler('contact_form')->resetCache();
    $data = json_decode((string) $this->translate($path)->getContent(), TRUE);
    $this->assertSame($entity->uuid(), $data['entity']['uuid']);
    $data = json_decode((string) $this->translate('/contact/feedback')->getContent(), TRUE);
    $this->assertSame($form->uuid(), $data['entity']['uuid']);
  }

}
