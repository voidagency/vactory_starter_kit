<?php

namespace Drupal\Tests\vactory_decoupled_webform\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\vactory_core\Services\VactoryDevTools;
use Drupal\webform\Entity\Webform;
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

/**
 * A decoupled webform submission when the reCAPTCHA service is unreachable.
 *
 * The captcha validation of the contrib recaptcha module is called through
 * the profile's decorated request method: the submission is refused with a
 * validation error, not a 500, and the network error is logged.
 * Redmine #73596.
 *
 * @see \Drupal\vactory_decoupled\ReCaptcha\RequestMethod\SafeDrupal8Post
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class RecaptchaNetworkErrorTest extends KernelTestBase implements LoggerInterface {

  use RfcLoggerTrait;
  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'file_entity',
    'image',
    'filter',
    'text',
    'path_alias',
    'captcha',
    'recaptcha',
    'serialization',
    'rest',
    'jsonapi',
    'jsonapi_extras',
    'webform',
    'vactory_private_files_decoupled',
    'vactory_decoupled_webform',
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
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 5) . '/vactory_decoupled.services.yml'));
    $definition = $services['services']['vactory_decoupled.recaptcha_drupal8post'];
    $container->register('vactory_decoupled.recaptcha_drupal8post', $definition['class'])
      ->setArguments([new Reference('http_client')])
      ->setDecoratedService($definition['decorates']);
    $container->register('vactory_core.tools', VactoryDevTools::class)
      ->setArguments([
        new Reference('entity_field.manager'),
        new Reference('keyvalue'),
        new Reference('language_manager'),
        new Reference('file_system'),
        new Reference('config.factory'),
      ]);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('webform_submission');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('file_entity', ['file_metadata']);
    $this->installSchema('webform', ['webform']);
    $this->installSchema('captcha', ['captcha_sessions']);
    $this->setInstallProfile('vactory_starter_kit');
    $this->installConfig(['system', 'user', 'filter', 'jsonapi_extras', 'webform', 'captcha', 'recaptcha']);
    $this->config('recaptcha.settings')
      ->set('site_key', 'test-site-key')
      ->set('secret_key', 'test-secret-key')
      ->save();
    $this->config('jsonapi_extras.settings')->set('path_prefix', 'api')->save();
    Role::load('anonymous')->grantPermission('access content')->save();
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
   * The unreachable verification service refuses the submission and logs it.
   */
  public function testWebformUnreachableServiceRefusedAndLogged(): void {
    Webform::create([
      'id' => 'recaptcha_network_error',
      'title' => 'reCAPTCHA network error',
      'elements' => [
        'message' => [
          '#type' => 'textfield',
          '#title' => 'Message',
          '#required' => TRUE,
        ],
        'captcha' => [
          '#type' => 'captcha',
          '#captcha_type' => 'recaptcha/reCAPTCHA',
        ],
      ],
    ])->save();
    $this->mockUnreachableService();

    $request = Request::create('/_webform', 'POST', [
      'webform_id' => 'recaptcha_network_error',
      'message' => 'Hello',
      'in_draft' => 'false',
      'g-recaptcha-response' => 'token',
    ], [], [], [
      'HTTP_ACCEPT' => 'application/json',
    ]);
    $response = $this->container->get('http_kernel')->handle($request);

    $this->assertSame(400, $response->getStatusCode(), (string) $response->getContent());
    $body = Json::decode((string) $response->getContent());
    $this->assertArrayHasKey('error', $body);
    $this->assertNotEmpty($body['error']);
    $this->assertSame(['Could not connect to service.'], $this->loggedMessages);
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

}
