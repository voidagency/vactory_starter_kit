<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\Normalizer\Value\CacheableNormalization;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_decoupled\VactoryDecoupledServiceProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * A normalization computed in a sub-request is read again by the next one.
 *
 * The JSON:API normalizations are written when the main request ends. Their
 * cache contexts were then resolved against the main request: a
 * normalization of a sub-request (block, list of a dynamic field, cross
 * content: q[entity_id] of the sub-request, its own route) was stored under
 * the values of the main request and never read again (Redmine #72667).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class SubRequestNormalizationCacheTest extends KernelTestBase {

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
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The module is not enabled (its dependencies are heavy): its service
    // provider is applied as on a site.
    $this->classLoader->addPsr4('Drupal\\vactory_decoupled\\', dirname(__DIR__, 3) . '/src');
    (new VactoryDecoupledServiceProvider())->alter($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['jsonapi']);
  }

  /**
   * The resource object of a user and its normalization, varying by "q".
   *
   * @return array
   *   The resource object, then the normalization parts.
   */
  protected function userNormalization(): array {
    $user = $this->createUser();
    $resource_type = $this->container->get('jsonapi.resource_type.repository')->get('user', 'user');
    $object = ResourceObject::createFromEntity($resource_type, $user);
    $varies = (new CacheableMetadata())->addCacheContexts(['url.query_args:q']);
    $parts = [
      'base' => ['type' => new CacheableNormalization($varies, 'user--user')],
      'fields' => ['name' => new CacheableNormalization($varies, $user->getAccountName())],
    ];
    return [$object, $parts];
  }

  /**
   * Normalizes in a sub-request as JsonApiClient does, then ends the request.
   *
   * @return array|false
   *   What the cacher returned in the sub-request before the normalization.
   */
  protected function normalizeInSubRequest(ResourceObject $object, array $parts, Request $sub_request) {
    $cacher = $this->container->get('jsonapi.normalization_cacher');
    $request_stack = $this->container->get('request_stack');
    $request_stack->push($sub_request);
    try {
      $cached = $cacher->get($object);
      if ($cached === FALSE) {
        $cacher->saveOnTerminate($object, $parts);
      }
    }
    finally {
      $request_stack->pop();
    }
    // The end of the main request, as the HTTP kernel dispatches it.
    $event = new TerminateEvent($this->container->get('http_kernel'), $request_stack->getMainRequest(), new Response());
    $this->container->get('event_dispatcher')->dispatch($event, KernelEvents::TERMINATE);
    return $cached;
  }

  /**
   * The second sub-request reads the normalization of the first.
   */
  public function testSubRequestNormalizationIsReadAgain(): void {
    [$object, $parts] = $this->userNormalization();
    // The main request (a page) and its sub-requests have different "q".
    $this->container->get('request_stack')->getMainRequest()->query->set('q', ['entity_id' => '1']);
    $sub = fn() => Request::create('/jsonapi/user/user/' . $object->getId(), 'GET', ['q' => ['entity_id' => '2']]);

    $this->assertFalse($this->normalizeInSubRequest($object, $parts, $sub()), 'Nothing cached yet.');
    $cached = $this->normalizeInSubRequest($object, $parts, $sub());
    $this->assertIsArray($cached, 'The second sub-request reads the normalization of the first.');
    $this->assertSame(['base', 'fields'], array_keys($cached));
  }

  /**
   * A sub-request with another "q" does not read it: the contexts still vary.
   */
  public function testOtherSubRequestDoesNotReadIt(): void {
    [$object, $parts] = $this->userNormalization();
    $this->container->get('request_stack')->getMainRequest()->query->set('q', ['entity_id' => '1']);
    $path = '/jsonapi/user/user/' . $object->getId();

    $this->normalizeInSubRequest($object, $parts, Request::create($path, 'GET', ['q' => ['entity_id' => '2']]));
    $this->assertFalse($this->normalizeInSubRequest($object, $parts, Request::create($path, 'GET', ['q' => ['entity_id' => '3']])));
  }

  /**
   * A normalization of the main request is still written for it.
   */
  public function testMainRequestNormalization(): void {
    [$object, $parts] = $this->userNormalization();
    $cacher = $this->container->get('jsonapi.normalization_cacher');
    $this->assertFalse($cacher->get($object));
    $cacher->saveOnTerminate($object, $parts);
    $request_stack = $this->container->get('request_stack');
    $event = new TerminateEvent($this->container->get('http_kernel'), $request_stack->getMainRequest(), new Response());
    $this->container->get('event_dispatcher')->dispatch($event, KernelEvents::TERMINATE);
    $this->assertIsArray($cacher->get($object));
  }

}
