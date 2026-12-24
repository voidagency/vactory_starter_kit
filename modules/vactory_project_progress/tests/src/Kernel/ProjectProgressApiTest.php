<?php

namespace Drupal\Tests\vactory_project_progress\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\simple_oauth_password_grant\Kernel\AuthorizedRequestBase;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Project progress routes: logged-in account, own progress (Redmine #73382).
 *
 * The Next front saves the progress with an OAuth token (password grant) and
 * sends the uuid of the account. Requests go through the HTTP kernel with a
 * token, as in production. A session cookie cannot be used in a kernel test:
 * in PHP CLI, the session middleware keeps the in-memory session and the
 * cookie provider never applies. The routes only read the current account,
 * whatever the provider.
 *
 * @group vactory_project_progress
 */
#[RunTestsInSeparateProcesses]
class ProjectProgressApiTest extends AuthorizedRequestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'vactory_project_progress',
  ];

  /**
   * Another ordinary account.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $other;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The field shipped by the module, without the rest of its config
    // (taxonomy, views), which the routes do not use.
    $directory = dirname(__DIR__, 3) . '/config/install/';
    FieldStorageConfig::create(Yaml::decode(file_get_contents($directory . 'field.storage.user.field_project_progress.yml')))->save();
    FieldConfig::create(Yaml::decode(file_get_contents($directory . 'field.field.user.user.field_project_progress.yml')))->save();
    // As on the sites: authenticated accounts may access content (the read
    // route required it until Redmine #73382).
    user_role_grant_permissions(UserInterface::AUTHENTICATED_ROLE, ['access content']);
    $this->user = User::load($this->user->id());
    $this->other = $this->drupalCreateUser();
    $this->other->set('field_project_progress', '{"step":{"completed":true}}')->save();
  }

  /**
   * Characterization: the front saves then reads its own progress.
   *
   * Same calls as the front: uuid of the account in the body and the query,
   * OAuth token. Passes before and after the fix.
   */
  public function testFrontSavesAndReadsOwnProgress(): void {
    $token = $this->accessToken();
    $data = '{"categ":{"total_coeff":40},"step":{"completed":true}}';

    $response = $this->send('POST', '/project-progress/post', ['data' => $data, 'uuid' => $this->user->uuid()], $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, $this->storedProgress($this->user));

    $response = $this->send('GET', '/project-progress/get?uuid=' . $this->user->uuid(), NULL, $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, json_decode((string) $response->getContent(), TRUE)['projectData']);
  }

  /**
   * Anonymous: no read, no write, whatever the uuid.
   */
  public function testAnonymousDenied(): void {
    $before = $this->storedProgress($this->other);
    $response = $this->send('POST', '/project-progress/post', ['data' => '{"x":1}', 'uuid' => $this->other->uuid()]);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertSame($before, $this->storedProgress($this->other));

    $response = $this->send('GET', '/project-progress/get?uuid=' . $this->other->uuid());
    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringNotContainsString('completed', (string) $response->getContent());
  }

  /**
   * An account cannot read or write the progress of another account.
   */
  public function testOtherAccountDenied(): void {
    $token = $this->accessToken();
    $before = $this->storedProgress($this->other);

    $response = $this->send('POST', '/project-progress/post', ['data' => '{"x":1}', 'uuid' => $this->other->uuid()], $token);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($before, $this->storedProgress($this->other));
    $this->assertNull($this->storedProgress($this->user));

    $response = $this->send('GET', '/project-progress/get?uuid=' . $this->other->uuid(), NULL, $token);
    $this->assertSame(403, $response->getStatusCode());
    $this->assertStringNotContainsString('completed', (string) $response->getContent());

    // An unknown uuid gets the same answer: no account lookup.
    $response = $this->send('GET', '/project-progress/get?uuid=00000000-0000-0000-0000-000000000000', NULL, $token);
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Without uuid, the routes use the current account.
   */
  public function testCurrentAccountWithoutUuid(): void {
    $token = $this->accessToken();
    $data = '{"step":{"completed":true}}';

    $response = $this->send('POST', '/project-progress/post', ['data' => $data], $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, $this->storedProgress($this->user));

    $response = $this->send('GET', '/project-progress/get', NULL, $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, json_decode((string) $response->getContent(), TRUE)['projectData']);
  }

  /**
   * An account with "administer users" may target another account.
   */
  public function testUserAdministratorTargetsAnotherAccount(): void {
    $admin = $this->drupalCreateUser(['administer users']);
    $admin->setPassword($this->password)->save();
    // A token carries a permission only through a scope of the client.
    $scope = Oauth2Scope::create([
      'name' => 'test:users',
      'description' => 'Administer users',
      'grant_types' => [
        'password' => ['status' => TRUE, 'description' => 'Administer users'],
      ],
      'umbrella' => FALSE,
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_PERMISSION,
      'granularity_configuration' => ['permission' => 'administer users'],
    ]);
    $scope->save();
    $this->client->get('scopes')->appendItem($scope->id());
    $this->client->save();
    $token = $this->accessToken($admin, $this->scope . ' test:users');
    $data = '{"step":{"completed":false}}';

    $response = $this->send('POST', '/project-progress/post', ['data' => $data, 'uuid' => $this->other->uuid()], $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, $this->storedProgress($this->other));

    $response = $this->send('GET', '/project-progress/get?uuid=' . $this->other->uuid(), NULL, $token);
    $this->assertSame(200, $response->getStatusCode());
    $this->assertSame($data, json_decode((string) $response->getContent(), TRUE)['projectData']);

    $response = $this->send('GET', '/project-progress/get?uuid=00000000-0000-0000-0000-000000000000', NULL, $token);
    $this->assertSame(400, $response->getStatusCode());
  }

  /**
   * Invalid bodies get a 400, not a server error.
   */
  public function testInvalidBody(): void {
    $token = $this->accessToken();
    $uuid = $this->user->uuid();
    $bodies = [
      '',
      'not json',
      '[]',
      '{"uuid":"' . $uuid . '"}',
      '{"uuid":"' . $uuid . '","data":"not json"}',
      // The front sends data as a JSON string; an object is refused.
      '{"uuid":"' . $uuid . '","data":{"x":1}}',
      '{"data":["x"]}',
      // The uuid must be a string.
      '{"uuid":{"a":1},"data":"{\\"x\\":1}"}',
      '{"uuid":["' . $uuid . '"],"data":"{\\"x\\":1}"}',
      '{"uuid":42,"data":"{\\"x\\":1}"}',
    ];
    foreach ($bodies as $body) {
      $request = Request::create('/project-progress/post', 'POST', [], [], [], [], $body);
      $request->headers->set('Authorization', 'Bearer ' . $token);
      $this->container->get('current_user')->setAccount(new AnonymousUserSession());
      $response = $this->httpKernel->handle($request);
      $this->assertSame(400, $response->getStatusCode(), $body . ' : ' . $response->getContent());
    }
    $this->assertNull($this->storedProgress($this->user));
  }

  /**
   * The "administer users" permission counts only when the token carries it.
   *
   * The account has the permission, its token has only the default scopes:
   * the permission of the token (scopes and roles) decides, not the roles of
   * the account.
   */
  public function testUserAdministratorTokenWithoutScopeDenied(): void {
    $admin = $this->drupalCreateUser(['administer users']);
    $admin->setPassword($this->password)->save();
    $token = $this->accessToken($admin);
    $before = $this->storedProgress($this->other);

    $response = $this->send('POST', '/project-progress/post', ['data' => '{"x":1}', 'uuid' => $this->other->uuid()], $token);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($before, $this->storedProgress($this->other));

    $response = $this->send('GET', '/project-progress/get?uuid=' . $this->other->uuid(), NULL, $token);
    $this->assertSame(403, $response->getStatusCode());
  }

  /**
   * Progress data is bounded: 32768 bytes accepted, one more refused.
   */
  public function testDataSizeLimit(): void {
    $token = $this->accessToken();
    $limit = 32768;

    $response = $this->send('POST', '/project-progress/post', ['data' => $this->jsonOfLength($limit + 1)], $token);
    $this->assertSame(413, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->storedProgress($this->user));

    $data = $this->jsonOfLength($limit);
    $response = $this->send('POST', '/project-progress/post', ['data' => $data], $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($data, $this->storedProgress($this->user));

    // A body announced larger than the limit is refused before it is read.
    $request = Request::create('/project-progress/post', 'POST', [], [], [], [], '{"data":"{\\"x\\":1}"}');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->headers->set('Content-Length', (string) (10 * $limit));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertSame(413, $this->httpKernel->handle($request)->getStatusCode());
  }

  /**
   * The save route checks the CSRF header of a session, not of a token.
   *
   * The token alone is accepted (the other tests); the same request with a
   * session cookie and without X-CSRF-Token is refused.
   */
  public function testCsrfHeaderRequiredWithSessionCookie(): void {
    $token = $this->accessToken();
    $request = Request::create('/project-progress/post', 'POST', [], [], [], [], json_encode(['data' => '{"x":1}']));
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, 'session-73382');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->httpKernel->handle($request);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->storedProgress($this->user));
  }

  /**
   * A JSON object of exactly $length bytes.
   */
  private function jsonOfLength(int $length): string {
    return '{"k":"' . str_repeat('a', $length - 8) . '"}';
  }

  /**
   * Sends a request through the HTTP kernel.
   */
  private function send(string $method, string $uri, ?array $body = NULL, ?string $token = NULL): Response {
    $content = $body === NULL ? NULL : json_encode($body);
    $request = Request::create($uri, $method, [], [], [], [], $content);
    $request->headers->set('Content-Type', 'application/json');
    if ($token) {
      $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    // Each request authenticates on its own, as a new PHP request would.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->httpKernel->handle($request);
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    return $response;
  }

  /**
   * Password grant token, as the front asks for it (test account by default).
   */
  private function accessToken(?UserInterface $account = NULL, ?string $scope = NULL): string {
    $request = Request::create($this->url->toString(), 'POST', [
      'grant_type' => 'password',
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'scope' => $scope ?? $this->scope,
      'username' => ($account ?? $this->user)->getAccountName(),
      'password' => $this->password,
    ]);
    $response = $this->httpKernel->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE)['access_token'];
  }

  /**
   * Progress stored on an account, read from the database.
   */
  private function storedProgress(UserInterface $account): ?string {
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    return User::load($account->id())->get('field_project_progress')->value;
  }

}
