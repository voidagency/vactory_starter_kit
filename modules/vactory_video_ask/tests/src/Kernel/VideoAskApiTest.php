<?php

namespace Drupal\Tests\vactory_video_ask\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\simple_oauth_password_grant\Kernel\AuthorizedRequestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Video ask route: logged-in account, bounded JSON (Redmine #73382).
 *
 * The Next front posts the answers of the questionnaire as JSON with an OAuth
 * token (password grant). Requests go through the HTTP kernel, as in
 * production.
 *
 * @group vactory_video_ask
 */
#[RunTestsInSeparateProcesses]
class VideoAskApiTest extends AuthorizedRequestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'vactory_video_ask',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The anonymous user entity, as on the sites.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    // The field shipped by the module (its only config).
    $directory = dirname(__DIR__, 3) . '/config/install/';
    FieldStorageConfig::create(Yaml::decode(file_get_contents($directory . 'field.storage.user.field_video_ask.yml')))->save();
    FieldConfig::create(Yaml::decode(file_get_contents($directory . 'field.field.user.user.field_video_ask.yml')))->save();
  }

  /**
   * Characterization: a logged-in account saves its answers, as the front.
   */
  public function testFrontSavesAnswers(): void {
    $body = '{"screen-1":"answer-a","screen-2":null}';
    $response = $this->post($body, $this->accessToken());
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame('Data saved successfully', json_decode((string) $response->getContent(), TRUE)['message']);
    $this->assertSame($body, $this->storedAnswers((int) $this->user->id()));
  }

  /**
   * Anonymous: refused, nothing written on the anonymous user entity.
   */
  public function testAnonymousDenied(): void {
    $response = $this->post('{"screen-1":"answer-a"}');
    $this->assertSame(403, $response->getStatusCode());
    $this->assertNull($this->storedAnswers(0));
  }

  /**
   * Invalid JSON gets a 400 (was a 500), a JSON scalar too.
   */
  public function testInvalidJson(): void {
    $token = $this->accessToken();
    foreach (['', 'not json', '{}', '[]', '"text"', '42', '{"a":'] as $body) {
      $response = $this->post($body, $token);
      $this->assertSame(400, $response->getStatusCode(), $body . ' : ' . $response->getContent());
    }
    $this->assertNull($this->storedAnswers((int) $this->user->id()));
  }

  /**
   * A body over the limit is refused with a 413, nothing written.
   */
  public function testBodyTooLarge(): void {
    $token = $this->accessToken();
    $body = json_encode(['screen-1' => str_repeat('a', 65536)]);
    $response = $this->post($body, $token);
    $this->assertSame(413, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->storedAnswers((int) $this->user->id()));

    // Just under the limit: accepted.
    $body = json_encode(['screen-1' => str_repeat('a', 65536 - 20)]);
    $this->assertLessThanOrEqual(65536, strlen($body));
    $response = $this->post($body, $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
  }

  /**
   * Posts a body to the route through the HTTP kernel.
   */
  private function post(string $body, ?string $token = NULL): Response {
    $request = Request::create('/videoask/post', 'POST', [], [], [], [], $body);
    $request->headers->set('Content-Type', 'application/json');
    if ($token) {
      $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    // Each request authenticates on its own, as a new PHP request would.
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    return $this->httpKernel->handle($request);
  }

  /**
   * Password grant token for the test account, as the front asks for it.
   */
  private function accessToken(): string {
    $request = Request::create($this->url->toString(), 'POST', [
      'grant_type' => 'password',
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'scope' => $this->scope,
      'username' => $this->user->getAccountName(),
      'password' => $this->password,
    ]);
    $response = $this->httpKernel->handle($request);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    return json_decode((string) $response->getContent(), TRUE)['access_token'];
  }

  /**
   * Answers stored on a user entity, read from the database.
   */
  private function storedAnswers(int $uid): ?string {
    $this->container->get('entity_type.manager')->getStorage('user')->resetCache();
    $account = User::load($uid);
    return $account ? $account->get('field_video_ask')->value : NULL;
  }

}
