<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled\JsonApiClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;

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

}
