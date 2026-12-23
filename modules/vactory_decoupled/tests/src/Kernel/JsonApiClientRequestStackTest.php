<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Routing\RouteMatch;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled\JsonApiClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Route;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * JSON:API sub-requests of JsonApiClient run with their own request current.
 *
 * Since Drupal 11, http_kernel.basic no longer pushes the request on Drupal's
 * request stack. The route and request_format cache contexts then read the
 * main request, and the Dynamic Page Cache serves the first sub-request's
 * response to every block and collection of a page (Redmine #72241).
 *
 * The kernel is replaced by a recorder that, like http_kernel.basic in
 * Drupal 11, does not push the request itself: the test fails without the
 * fix on Drupal 10 and 11 alike.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiClientRequestStackTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'serialization',
    'jsonapi',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['jsonapi']);
    $this->container->get('router.builder')->rebuild();
    // The module is not enabled (its dependencies are heavy): load its class.
    $this->container->get('class_loader')
      ->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
  }

  /**
   * Each sub-request is the current request while the kernel handles it.
   */
  public function testSubRequestIsCurrentRequest(): void {
    $first = $this->createUser();
    $second = $this->createUser();

    $request_stack = $this->container->get('request_stack');
    $kernel = new class($request_stack) implements HttpKernelInterface {

      /**
       * Paths of the current request seen while handling.
       *
       * @var string[]
       */
      public array $seenPaths = [];

      /**
       * Builds the recorder.
       */
      public function __construct(private RequestStack $requestStack) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        $this->seenPaths[] = $this->requestStack->getCurrentRequest()->getPathInfo();
        return new Response('{}', 200, ['x-drupal-cache-tags' => 'user_list']);
      }

    };

    $client = new JsonApiClient(
      $kernel,
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $request_stack,
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
    $main = $request_stack->getCurrentRequest();

    $client->serializeIndividual($first);
    $client->serializeIndividual($second);

    $this->assertSame([
      '/jsonapi/user/user/' . $first->uuid(),
      '/jsonapi/user/user/' . $second->uuid(),
    ], $kernel->seenPaths);
    $this->assertSame($main, $request_stack->getCurrentRequest(), 'The sub-request is popped from the stack.');
  }

  /**
   * A "q" query parameter that is not an array does not break the client.
   *
   * The sub-request adds entity_id and entity_bundle to q: a string such as
   * ?q=abc gave "Cannot access offset of type string on string", a 500 on
   * every page with a block or a collection (Redmine #72274).
   */
  public function testStringQueryParameter(): void {
    $request_stack = $this->container->get('request_stack');
    $request_stack->push(Request::create('/jsonapi/user/user', 'GET', ['q' => 'abc']));
    $kernel = new class() implements HttpKernelInterface {

      /**
       * The query of the last sub-request.
       *
       * @var array
       */
      public array $query = [];

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        $this->query = $request->query->all();
        return new Response('{}');
      }

    };
    $client = new JsonApiClient(
      $kernel,
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $request_stack,
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
    $client->serializeIndividual($this->createUser());
    $request_stack->pop();
    $this->assertIsArray($kernel->query['q'] ?? []);
    $this->assertNotContains('abc', (array) ($kernel->query['q'] ?? []));
  }

  /**
   * With an entity on the route, ?q=abc gives the entity, not an error.
   *
   * The sub-request adds entity_id and entity_bundle to q: on a string, this
   * raised "Cannot access offset of type string on string" (Redmine #72274).
   */
  public function testStringQueryParameterWithRouteEntity(): void {
    $user = $this->createUser();
    $request_stack = $this->container->get('request_stack');
    $request_stack->push(Request::create('/jsonapi/user/user/' . $user->uuid(), 'GET', ['q' => 'abc']));
    $kernel = new class() implements HttpKernelInterface {

      /**
       * The query of the last sub-request.
       *
       * @var array
       */
      public array $query = [];

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        $this->query = $request->query->all();
        return new Response('{}');
      }

    };
    // As on a JSON:API route: the entity in the path, the resource type in
    // the route defaults.
    $route = new Route('/jsonapi/user/user/{entity}', ['resource_type' => 'user']);
    $route_match = new RouteMatch('jsonapi.user--user.individual', $route, [
      'entity' => $user,
      'resource_type' => 'user',
    ]);
    $client = new JsonApiClient(
      $kernel,
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $request_stack,
      $route_match,
      $this->container->get('logger.factory'),
    );
    $client->serializeIndividual($user);
    $request_stack->pop();
    $this->assertSame([
      'entity_bundle' => 'user',
      'entity_id' => $user->id(),
    ], $kernel->query['q'] ?? NULL);
  }

  /**
   * Missing cache headers on the response give empty lists, not a warning.
   */
  public function testResponseWithoutCacheHeaders(): void {
    $request_stack = $this->container->get('request_stack');
    $kernel = new class() implements HttpKernelInterface {

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        return new Response('{}');
      }

    };
    $client = new JsonApiClient(
      $kernel,
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $request_stack,
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
    $result = $client->serializeIndividual($this->createUser());
    $this->assertSame([''], $result['cache']['tags']);
  }

  /**
   * Each page gives its "q", cookies and session to its sub-requests.
   *
   * The client kept the request of its construction: in a process that serves
   * several requests, the sub-requests of the second page left with the
   * search, the cookies and the session of the first (Redmine #73153).
   */
  public function testSuccessivePages(): void {
    $user = $this->createUser();
    $request_stack = $this->container->get('request_stack');
    $kernel = new class() implements HttpKernelInterface {

      /**
       * Query, cookies and session of each sub-request.
       *
       * @var array[]
       */
      public array $seen = [];

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        $this->seen[] = [
          'q' => $request->query->all()['q'] ?? NULL,
          'cookies' => $request->cookies->all(),
          'session' => $request->hasSession() ? $request->getSession()->get('page') : NULL,
        ];
        return new Response('{}');
      }

    };
    $pages = [];
    foreach (['first', 'second'] as $name) {
      $session = new Session(new MockArraySessionStorage());
      $session->set('page', $name);
      $cookies = [$session->getName() => $name, 'page' => $name];
      $page = Request::create('/' . $name, 'GET', ['q' => ['search' => $name]], $cookies);
      $page->setSession($session);
      $pages[$name] = $page;
    }

    $kernel_main = $request_stack->pop();
    $request_stack->push($pages['first']);
    $client = new JsonApiClient(
      $kernel,
      $this->container->get('jsonapi.resource_type.repository'),
      $this->container->get('session'),
      $request_stack,
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
    $client->serializeIndividual($user);
    $request_stack->pop();
    $request_stack->push($pages['second']);
    $client->serializeIndividual($user);
    $request_stack->pop();
    $request_stack->push($kernel_main);

    $this->assertSame('first', $kernel->seen[0]['q']['search'] ?? NULL);
    $this->assertSame('first', $kernel->seen[0]['cookies']['page'] ?? NULL);
    $this->assertSame('first', $kernel->seen[0]['session']);
    $this->assertSame('second', $kernel->seen[1]['q']['search'] ?? NULL, 'The search of the second page.');
    $this->assertSame('second', $kernel->seen[1]['cookies']['page'] ?? NULL, 'The cookies of the second page.');
    $this->assertSame('second', $kernel->seen[1]['session'], 'The session of the second page.');
  }

}
