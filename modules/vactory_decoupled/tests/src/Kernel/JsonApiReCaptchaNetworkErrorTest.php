<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;
use ReCaptcha\ReCaptcha;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A JSON:API request when the reCAPTCHA verification service is unreachable.
 *
 * The verification web service is replaced by a mocked HTTP client that
 * throws a network error, as when Google is unreachable. The request must be
 * refused with a JSON:API error document, not a 500, and the error logged.
 * Redmine #73596.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\JsonApiReCaptchaSubscriber
 * @see \Drupal\vactory_decoupled\ReCaptcha\RequestMethod\SafeDrupal8Post
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiReCaptchaNetworkErrorTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;

  /**
   * Services of vactory_decoupled.services.yml under test.
   */
  const SERVICES = [
    'vactory_decoupled.jsonapi_recaptcha_subscriber',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'language',
    'path_alias',
    'serialization',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_user_resources',
  ];

  /**
   * The messages logged to the 'reCAPTCHA web service' channel.
   *
   * @var string[]
   */
  protected array $loggedMessages = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->setParameter('jsonapi.base_path', '/api');
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    foreach (static::SERVICES as $id) {
      if (!isset($services['services'][$id])) {
        continue;
      }
      $definition = $services['services'][$id];
      $arguments = array_map(
        static fn(string $argument) => new Reference(ltrim($argument, '@')),
        $definition['arguments'] ?? []
      );
      $container->register($id, $definition['class'])
        ->setArguments($arguments)
        ->addTag('event_subscriber');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('configurable_language');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user', 'language', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    $GLOBALS['config']['recaptcha.settings']['secret_key'] = 'test-secret-key';
    $this->container->get('config.factory')->reset('recaptcha.settings');
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['name' => 'member', 'mail' => 'member@example.com', 'status' => 1])->save();
    $this->container->get('router.builder')->rebuild();
    $this->container->get('logger.factory')->addLogger($this);
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'reCAPTCHA web service') {
      $placeholders = $this->container->get('logger.log_message_parser')
        ->parseMessagePlaceholders($message, $context);
      $this->loggedMessages[] = strtr((string) $message, $placeholders);
    }
  }

  /**
   * The unreachable verification service refuses the request and logs it.
   */
  public function testJsonApiUnreachableServiceRefusedAndLogged(): void {
    $this->protect('/api/user/password/reset');
    $this->mockUnreachableService();
    $response = $this->postReset('/api/user/password/reset', ['g-recaptcha-response' => 'token']);

    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $error = Json::decode((string) $response->getContent())['errors'][0];
    $this->assertSame('403', $error['status']);
    $this->assertSame('/data/attributes/captcha', $error['source']['pointer']);
    $this->assertNotEmpty($error['detail']);
    $this->assertSame(['Could not connect to service.'], $this->loggedMessages);
  }

  /**
   * Sets the protected paths, one per line, as in the back office.
   */
  protected function protect(string ...$paths): void {
    $GLOBALS['config']['vactory_decoupled.settings']['routes'] = implode("\n", $paths);
    $this->container->get('config.factory')->reset('vactory_decoupled.settings');
  }

  /**
   * Replaces the HTTP client with one that cannot reach the service.
   */
  protected function mockUnreachableService(): void {
    $request = new Psr7Request('POST', ReCaptcha::SITE_VERIFY_URL);
    $handler = new MockHandler([
      new ConnectException('Could not resolve host: www.google.com', $request),
    ]);
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($handler)]));
  }

  /**
   * Posts a password reset request on a path.
   */
  protected function postReset(string $path, array $document = []): Response {
    $document += [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => ['mail' => 'member@example.com'],
      ],
    ];
    $request = Request::create($path, 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], Json::encode($document));
    return $this->container->get('http_kernel')->handle($request);
  }

}
