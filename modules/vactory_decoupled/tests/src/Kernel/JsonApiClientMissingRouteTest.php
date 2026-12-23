<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_decoupled\JsonApiClient;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A JSON:API collection without route renders empty, without exception.
 *
 * A collection widget can name a resource disabled by JSON:API Extras or a
 * removed bundle: its route does not exist. JsonApiClient::serialize() threw
 * (RouteNotFoundException, or an error for an unknown resource type) and the
 * whole page failed (Redmine #72275).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiClientMissingRouteTest extends KernelTestBase {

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
   * Number of sub-requests sent to the kernel.
   *
   * @var int
   */
  protected int $subRequests = 0;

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
   * Builds the client with a resource type repository and a counting kernel.
   */
  protected function client(ResourceTypeRepositoryInterface $repository): JsonApiClient {
    $test = $this;
    $kernel = new class($test) implements HttpKernelInterface {

      /**
       * Builds the kernel.
       */
      public function __construct(private JsonApiClientMissingRouteTest $test) {}

      /**
       * {@inheritdoc}
       */
      public function handle(Request $request, int $type = self::MAIN_REQUEST, bool $catch = TRUE): Response {
        $this->test->countSubRequest();
        return new Response('{"data":["sent"]}');
      }

    };
    return new JsonApiClient(
      $kernel,
      $repository,
      $this->container->get('session'),
      $this->container->get('request_stack'),
      $this->container->get('current_route_match'),
      $this->container->get('logger.factory'),
    );
  }

  /**
   * Counts a sub-request.
   */
  public function countSubRequest(): void {
    $this->subRequests++;
  }

  /**
   * Asserts an empty collection, without sub-request.
   */
  protected function assertEmptyCollection(array $result): void {
    $this->assertSame(['data' => []], Json::decode($result['data']));
    $this->assertSame(['jsonapi_resource_types'], $result['cache']['tags']);
    $this->assertSame(0, $this->subRequests);
  }

  /**
   * An unknown resource type gives an empty collection.
   */
  public function testUnknownResourceType(): void {
    $client = $this->client($this->container->get('jsonapi.resource_type.repository'));
    $this->assertEmptyCollection($client->serialize('node--missing_bundle'));
  }

  /**
   * A resource type without route (disabled resource) gives an empty list.
   */
  public function testResourceTypeWithoutRoute(): void {
    $resource_type = $this->createMock(ResourceType::class);
    $resource_type->method('getTypeName')->willReturn('node--disabled');
    $repository = $this->createMock(ResourceTypeRepositoryInterface::class);
    $repository->method('getByTypeName')->willReturn($resource_type);
    $this->assertEmptyCollection($this->client($repository)->serialize('node--disabled'));
  }

  /**
   * A resource with a route is still fetched by a sub-request.
   */
  public function testResourceWithRoute(): void {
    $client = $this->client($this->container->get('jsonapi.resource_type.repository'));
    $result = $client->serialize('user--user');
    $this->assertSame(['data' => ['sent']], Json::decode($result['data']));
    $this->assertSame(1, $this->subRequests);
  }

}
