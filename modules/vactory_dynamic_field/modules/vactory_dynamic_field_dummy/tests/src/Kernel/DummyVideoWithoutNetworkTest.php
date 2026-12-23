<?php

namespace Drupal\Tests\vactory_dynamic_field_dummy\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\media\Traits\MediaTypeCreationTrait;
use Drupal\vactory_dynamic_field_dummy\Services\GenerateDummyPageService;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\Create;
use Psr\Http\Message\RequestInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The video of the dummy content does not call the network.
 *
 * A dummy page created a remote_video media (YouTube): saving it fetches the
 * oEmbed providers list (oembed.com), the resource and its thumbnail from the
 * provider (Redmine #72981). The HTTP client of Drupal is replaced by one that
 * records and refuses every request (host without network).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DummyVideoWithoutNetworkTest extends KernelTestBase {

  use MediaTypeCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'media',
    'vactory_dynamic_field_dummy',
  ];

  /**
   * URLs requested through the HTTP client.
   *
   * @var string[]
   */
  public static array $requests = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $container->register('http_client', Client::class)
      ->setFactory([static::class, 'refusingClient']);
  }

  /**
   * HTTP client that records each request and refuses it.
   */
  public static function refusingClient(): Client {
    $handler = HandlerStack::create(function (RequestInterface $request) {
      static::$requests[] = (string) $request->getUri();
      return Create::rejectionFor(new ConnectException('Network is unreachable', $request));
    });
    return new Client(['handler' => $handler]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    static::$requests = [];
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('media');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'field', 'image', 'media']);
    $this->createMediaType('oembed:video', ['id' => 'remote_video']);
  }

  /**
   * A remote video field is left empty, without request nor media.
   */
  public function testRemoteVideoWithoutNetwork(): void {
    $content = GenerateDummyPageService::prepareContent([
      'fields' => [
        'video' => ['type' => 'remote_video', 'label' => 'Video'],
      ],
    ]);

    $this->assertSame([], static::$requests);
    $this->assertNull($content[0]['video']);
    $this->assertSame(0, (int) $this->container->get('entity_type.manager')
      ->getStorage('media')->getQuery()->accessCheck(FALSE)->count()->execute());
  }

  /**
   * A remote example is not fetched either.
   */
  public function testRemoteVideoExampleWithoutNetwork(): void {
    $content = GenerateDummyPageService::prepareContent([
      'fields' => [
        'video' => ['type' => 'remote_video', 'label' => 'Video'],
      ],
      'examples' => ['fields' => [['video' => 'https://www.youtube.com/watch?v=example']]],
    ]);

    $this->assertSame([], static::$requests);
    $this->assertNull($content[0]['video']);
  }

}
