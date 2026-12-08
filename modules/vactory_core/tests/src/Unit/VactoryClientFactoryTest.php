<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_core\VactoryClientFactory;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/**
 * Tests the http_client_factory decorator of vactory_core.
 *
 * @coversDefaultClass \Drupal\vactory_core\VactoryClientFactory
 * @group vactory_core
 */
class VactoryClientFactoryTest extends UnitTestCase {

  /**
   * Requests seen by the handler.
   *
   * @var array
   */
  protected array $history = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    new Settings([]);
  }

  /**
   * Builds the decorator around the core client factory.
   *
   * @param mixed $setting
   *   Value of vactory_core.global_config:http_client_ssl_verification.
   *
   * @return \Drupal\vactory_core\VactoryClientFactory
   *   The decorator, whose shared handler stack records the requests.
   */
  protected function factory($setting): VactoryClientFactory {
    $this->history = [];
    $stack = HandlerStack::create(new MockHandler(array_fill(0, 2, new Response(200))));
    $stack->push(Middleware::history($this->history));
    $config_factory = $this->getConfigFactoryStub([
      'vactory_core.global_config' => ['http_client_ssl_verification' => $setting],
    ]);
    return new VactoryClientFactory(new ClientFactory($stack), $stack, $config_factory);
  }

  /**
   * SSL verification is not disabled unless the setting says so.
   *
   * @covers ::fromOptions
   * @dataProvider providerVerify
   */
  public function testVerify($setting, array $client_options, array $request_options, $expected): void {
    $client = $this->factory($setting)->fromOptions($client_options);
    $client->request('GET', 'https://example.com', $request_options);
    $this->assertSame($expected, $this->history[0]['options']['verify']);
  }

  /**
   * Data provider for testVerify().
   */
  public static function providerVerify(): array {
    $caller = ['timeout' => 5, 'headers' => ['Accept' => 'application/json']];
    return [
      'setting missing: verified' => [NULL, $caller, [], TRUE],
      'setting enabled' => [TRUE, $caller, [], TRUE],
      'setting disabled' => [FALSE, $caller, [], FALSE],
      'setting disabled as 0' => [0, [], [], FALSE],
      'client verify wins over disabled setting' => [
        FALSE,
        ['verify' => '/etc/ca.pem'],
        [],
        '/etc/ca.pem',
      ],
      'request verify wins over disabled setting' => [
        FALSE,
        [],
        ['verify' => '/etc/ca.pem'],
        '/etc/ca.pem',
      ],
    ];
  }

  /**
   * Building a client does not read the configuration.
   *
   * A configuration override may need services that depend on http_client:
   * reading overridden configuration while http_client is built is a circular
   * reference (Redmine #72270).
   *
   * @covers ::fromOptions
   */
  public function testBuildingDoesNotReadConfig(): void {
    $config_factory = $this->createMock('Drupal\Core\Config\ConfigFactoryInterface');
    $config_factory->expects($this->never())->method('get');
    $stack = HandlerStack::create(new MockHandler());
    $factory = new VactoryClientFactory(new ClientFactory($stack), $stack, $config_factory);
    $factory->fromOptions(['timeout' => 5]);
  }

  /**
   * The shared handler stack is not changed by the clients built.
   *
   * @covers ::fromOptions
   */
  public function testSharedStackUnchanged(): void {
    $stack = HandlerStack::create(new MockHandler([new Response(200)]));
    $before = (string) $stack;
    $client = $this->factory(FALSE)->fromOptions(['handler' => $stack]);
    $this->assertSame($before, (string) $stack);
    $this->assertInstanceOf(HandlerStack::class, $client->getConfig('handler'));
  }

}
