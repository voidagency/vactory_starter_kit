<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled\JsonApiClient;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * JSON:API sub-requests of JsonApiClient run with their own request current.
 *
 * Since Drupal 11, http_kernel.basic no longer pushes the request on Drupal's
 * request stack. The route and request_format cache contexts then read the
 * main request, and the Dynamic Page Cache serves the first sub-request's
 * response to every block and collection of a page (Redmine #72241).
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
   * Paths of the current request seen by REQUEST listeners.
   *
   * @var string[]
   */
  protected array $seenPaths = [];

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
    $this->container->get('event_dispatcher')->addListener(
      KernelEvents::REQUEST,
      function (RequestEvent $event) use ($request_stack) {
        if (!$event->isMainRequest()) {
          $this->seenPaths[] = $request_stack->getCurrentRequest()->getPathInfo();
        }
      },
      1000,
    );

    $client = new JsonApiClient(
      $this->container->get('http_kernel.basic'),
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
    ], $this->seenPaths);
    $this->assertSame($main, $request_stack->getCurrentRequest(), 'The sub-request is popped from the stack.');
  }

}
