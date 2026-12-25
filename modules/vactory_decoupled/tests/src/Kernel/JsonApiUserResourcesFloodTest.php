<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Password reset and registration through JSON:API (jsonapi_user_resources).
 *
 * Characterization: goes through the HTTP kernel and the real routes
 * (POST /api/user/password/reset, POST /api/user/register), as an anonymous
 * visitor. Redmine #73384.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiUserResourcesFloodTest extends KernelTestBase {

  use AssertMailTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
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
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->set('verify_mail', FALSE)
      ->save();
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'mail' => 'admin@example.com', 'status' => 1])->save();
    User::create(['name' => 'member', 'mail' => 'member@example.com', 'status' => 1])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Reset for an existing e-mail: 202, mail sent.
   */
  public function testResetExistingMail(): void {
    $response = $this->postReset('member@example.com');
    $this->assertSame(202, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame([
      'data' => [],
      'meta' => ['message' => 'Password reset requested for member (member@example.com).'],
    ], $this->body($response));
    $this->assertCount(1, $this->getMails());
  }

  /**
   * Reset for an unknown e-mail: 422, no mail.
   */
  public function testResetUnknownMail(): void {
    $response = $this->postReset('nobody@example.com');
    $this->assertSame(422, $response->getStatusCode(), (string) $response->getContent());
    $this->assertStringContainsString('Unrecognized username or email address.', (string) $response->getContent());
    $this->assertCount(0, $this->getMails());
  }

  /**
   * Successive resets for the same e-mail: no limit.
   */
  public function testResetRepeated(): void {
    for ($i = 1; $i <= 8; $i++) {
      $response = $this->postReset('member@example.com');
      $this->assertSame(202, $response->getStatusCode(), "Request $i");
    }
    $this->assertCount(8, $this->getMails());
  }

  /**
   * Successive registrations for the same e-mail: no limit.
   */
  public function testRegistrationRepeated(): void {
    for ($i = 1; $i <= 8; $i++) {
      $response = $this->postRegistration("visitor$i", 'visitor@example.com');
      $this->assertNotSame(429, $response->getStatusCode(), "Request $i");
    }
  }

  /**
   * Returns a response document without its jsonapi member.
   */
  protected function body(Response $response): array {
    $document = Json::decode((string) $response->getContent());
    unset($document['jsonapi']);
    return $document;
  }

  /**
   * Posts a password reset request.
   */
  protected function postReset(string $mail, array $server = []): Response {
    return $this->post('/api/user/password/reset', [
      'data' => [
        'type' => 'user--password-reset',
        'attributes' => ['mail' => $mail],
      ],
    ], $server);
  }

  /**
   * Posts a registration request.
   */
  protected function postRegistration(string $name, string $mail, array $server = []): Response {
    return $this->post('/api/user/register', [
      'data' => [
        'type' => 'user--user',
        'attributes' => [
          'name' => $name,
          'mail' => $mail,
          'pass' => 'Visitor-secret-1',
        ],
      ],
    ], $server);
  }

  /**
   * Posts a JSON:API document as an anonymous visitor.
   */
  protected function post(string $path, array $document, array $server = []): Response {
    $request = Request::create($path, 'POST', [], [], [], $server + [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], Json::encode($document));
    return $this->container->get('http_kernel')->handle($request);
  }

}
