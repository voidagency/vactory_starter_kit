<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paths protected by reCAPTCHA (vactory_decoupled.settings:routes).
 *
 * Goes through the HTTP kernel and the real password reset route of
 * jsonapi_user_resources, on a site with language prefixes. No reCAPTCHA
 * secret key is set: a protected request is always refused. Redmine #73384.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\JsonApiReCaptchaSubscriber
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiReCaptchaRoutesTest extends KernelTestBase {

  use AssertMailTrait;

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
    'serialization',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_user_resources',
  ];

  /**
   * {@inheritdoc}
   *
   * The module is not installed, so its config schema is not loaded.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->setParameter('jsonapi.base_path', '/api');
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    foreach (static::SERVICES as $id) {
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
    $this->installConfig(['system', 'user', 'language', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    foreach (['fr', 'ar'] as $langcode) {
      ConfigurableLanguage::createFromLangcode($langcode)->save();
    }
    $this->config('language.negotiation')
      ->set('url.prefixes', ['en' => 'en', 'fr' => 'fr', 'ar' => 'ar'])
      ->save();
    $this->container->get('kernel')->rebuildContainer();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['name' => 'member', 'mail' => 'member@example.com', 'status' => 1])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Sets the protected paths, one per line, as in the back office.
   */
  protected function protect(string ...$paths): void {
    $this->config('vactory_decoupled.settings')
      ->set('routes', implode("\n", $paths))
      ->save();
  }

  /**
   * Current matching: each spelling of the path routed and checked.
   */
  public function testCurrentMatching(): void {
    $this->protect('/api/user/password/reset', '/fr/api/user/password/reset');
    $codes = [];
    foreach ([
      '/api/user/password/reset',
      '/en/api/user/password/reset',
      '/fr/api/user/password/reset',
      '/ar/api/user/password/reset',
      '/api/user/password/reset/',
      '/fr/api/user/password/reset/',
      '/API/user/password/reset',
      '/fr/API/User/Password/Reset',
    ] as $path) {
      $codes[$path] = $this->postReset($path)->getStatusCode();
    }
    $this->assertSame([
      '/api/user/password/reset' => 403,
      '/en/api/user/password/reset' => 202,
      '/fr/api/user/password/reset' => 403,
      '/ar/api/user/password/reset' => 202,
      '/api/user/password/reset/' => 202,
      '/fr/api/user/password/reset/' => 202,
      '/API/user/password/reset' => 202,
      '/fr/API/User/Password/Reset' => 202,
    ], $codes);
  }

  /**
   * A refused request: 403, error pointing at the captcha attribute.
   */
  public function testRefusalFormat(): void {
    $this->protect('/api/user/password/reset');
    $response = $this->postReset('/api/user/password/reset');
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $error = Json::decode((string) $response->getContent())['errors'][0];
    $this->assertSame('403', $error['status']);
    $this->assertSame('Forbidden', $error['title']);
    $this->assertSame('/data/attributes/captcha', $error['source']['pointer']);
    $this->assertSame([], $this->getMails());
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
