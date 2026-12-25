<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Form\FormState;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\path_alias\Entity\PathAlias;
use Drupal\user\Entity\User;
use Drupal\vactory_decoupled\Form\DecoupledSettingsForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Paths protected by reCAPTCHA (vactory_decoupled.settings:routes).
 *
 * Goes through the HTTP kernel and the real password reset route of
 * jsonapi_user_resources, on a site with language prefixes. No reCAPTCHA
 * secret key is set: a protected request is always refused. The
 * vactory_decoupled module has too many dependencies to be installed in a
 * Kernel test: its services are registered from its own services.yml.
 * Redmine #73384.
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
    'vactory_decoupled.jsonapi_user_flood_subscriber',
    'vactory_decoupled.user_resources_route_subscriber',
    'vactory_decoupled.user_registration_fields_subscriber',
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
   *
   * Set as a settings.php override: the module is not installed, its config
   * schema is not loaded.
   */
  protected function protect(string ...$paths): void {
    $GLOBALS['config']['vactory_decoupled.settings']['routes'] = implode("\n", $paths);
    $this->container->get('config.factory')->reset('vactory_decoupled.settings');
  }

  /**
   * Every spelling of a listed path is protected, in every language.
   */
  public function testEverySpellingProtected(): void {
    $this->protect('/api/user/password/reset', '/fr/api/user/password/reset');
    $this->assertProtected();
  }

  /**
   * A path listed for one language only protects every language.
   */
  public function testPathListedWithPrefix(): void {
    $this->protect('/fr/api/user/password/reset');
    $this->assertProtected();
  }

  /**
   * A line without leading slash is a route name.
   */
  public function testRouteName(): void {
    $this->protect('jsonapi_user_resources.password_reset');
    $this->assertProtected();
  }

  /**
   * Paths and route names not listed leave the password reset unprotected.
   */
  public function testOtherPathsNotProtected(): void {
    $this->protect("/api/user/user\n/fr/oauth/login-token\n\n  \njsonapi_user_resources.registration");
    foreach (['/api/user/password/reset', '/fr/api/user/password/reset'] as $path) {
      $this->assertSame(202, $this->postReset($path)->getStatusCode(), $path);
    }
    // A g-recaptcha-response member at the top level of the document (where
    // the front sends the token) does not break the JSON:API request. The
    // path is not protected here: the token itself is not checked.
    $response = $this->postReset('/fr/api/user/password/reset', ['g-recaptcha-response' => 'token']);
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * A listed path matches the path of the route reached through an alias.
   *
   * The requested path (/reset-alias) is not listed: only the comparison
   * with the path of the matched route protects it.
   */
  public function testMatchedRoutePath(): void {
    PathAlias::create([
      'path' => '/api/user/password/reset',
      'alias' => '/reset-alias',
      'langcode' => 'und',
    ])->save();
    $this->protect('/api/user/password/reset');
    $response = $this->postReset('/reset-alias');
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->protect('/api/user/user');
    $this->assertSame(202, $this->postReset('/reset-alias')->getStatusCode(), 'The alias reaches the reset route.');
  }

  /**
   * The settings form refuses a line that is neither a path nor a route.
   */
  public function testFormRefusesUnknownRouteName(): void {
    $form_object = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(DecoupledSettingsForm::class);
    $errors = [];
    foreach ([
      'unknown' => "/api/user/user\njsonapi_user_resources.password_rest",
      'known' => "/api/user/user\njsonapi_user_resources.password_reset\n\n/fr/x",
    ] as $case => $routes) {
      $form = [];
      $form_state = (new FormState())->setValues(['routes' => $routes]);
      $form_object->validateForm($form, $form_state);
      $errors[$case] = array_map('strval', $form_state->getErrors());
    }
    $this->assertSame(['known' => []], array_intersect_key($errors, ['known' => 1]));
    $this->assertCount(1, $errors['unknown']);
    $this->assertStringContainsString('jsonapi_user_resources.password_rest', reset($errors['unknown']));
  }

  /**
   * A request refused by the captcha is not counted by the attempt limit.
   */
  public function testRefusalNotCounted(): void {
    $this->protect('/api/user/password/reset');
    for ($i = 1; $i <= 6; $i++) {
      $this->assertSame(403, $this->postReset('/api/user/password/reset')->getStatusCode(), "Request $i");
    }
    $this->protect('');
    $this->assertSame(202, $this->postReset('/api/user/password/reset')->getStatusCode());
  }

  /**
   * Asserts the password reset is refused on every spelling of its path.
   */
  protected function assertProtected(): void {
    $codes = [];
    $paths = [
      '/api/user/password/reset',
      '/en/api/user/password/reset',
      '/fr/api/user/password/reset',
      '/ar/api/user/password/reset',
      '/api/user/password/reset/',
      '/fr/api/user/password/reset/',
      '/API/user/password/reset',
      '/fr/API/User/Password/Reset',
    ];
    foreach ($paths as $path) {
      $codes[$path] = $this->postReset($path)->getStatusCode();
    }
    $this->assertSame(array_fill_keys($paths, 403), $codes);
    $this->assertSame([], $this->getMails());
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
