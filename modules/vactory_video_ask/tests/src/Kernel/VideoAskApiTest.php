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
   * Answers are bounded: 3072 bytes accepted, one more refused.
   *
   * The answers are copied into each OAuth token of the account (claim
   * profile.videoask): at the limit, the token must still fit in one request
   * header (8 KB, the default buffer of nginx).
   */
  public function testBodySizeLimit(): void {
    $token = $this->accessToken();
    $limit = 3072;

    $response = $this->post($this->jsonOfLength($limit + 1), $token);
    $this->assertSame(413, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->storedAnswers((int) $this->user->id()));

    $body = $this->jsonOfLength($limit);
    $response = $this->post($body, $token);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame($body, $this->storedAnswers((int) $this->user->id()));

    // The token issued now carries the answers and fits in a header line.
    $token = $this->accessToken();
    $claims = json_decode(base64_decode(strtr(explode('.', $token)[1], '-_', '+/')), TRUE);
    $this->assertSame(json_decode($body, TRUE), $claims['profile']['videoask'] ?? NULL);
    // Under 8 KB with room left for the claims a site adds.
    $this->assertLessThan(6144, strlen('Authorization: Bearer ' . $token));

    // Within the limit as sent, over it once escaped as in the token.
    $escaped = '{"k":"' . str_repeat('/', $limit - 8) . '"}';
    $this->assertSame(413, $this->post($escaped, $token)->getStatusCode());

    // A body announced larger than the limit is refused before it is read.
    $request = Request::create('/videoask/post', 'POST', [], [], [], [], '{"a":1}');
    $request->headers->set('Authorization', 'Bearer ' . $token);
    $request->headers->set('Content-Length', (string) (10 * $limit));
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $this->assertSame(413, $this->httpKernel->handle($request)->getStatusCode());
  }

  /**
   * The route checks the CSRF header of a session, not of a token.
   */
  public function testCsrfHeaderRequiredWithSessionCookie(): void {
    $request = Request::create('/videoask/post', 'POST', [], [], [], [], '{"a":1}');
    $name = $this->container->get('session_configuration')->getOptions($request)['name'];
    $request->cookies->set($name, 'session-73382');
    $request->headers->set('Authorization', 'Bearer ' . $this->accessToken());
    $this->container->get('current_user')->setAccount(new AnonymousUserSession());
    $response = $this->httpKernel->handle($request);
    $this->assertSame(403, $response->getStatusCode(), (string) $response->getContent());
    $this->assertNull($this->storedAnswers((int) $this->user->id()));
  }

  /**
   * A JSON object of exactly $length bytes.
   */
  private function jsonOfLength(int $length): string {
    return '{"k":"' . str_repeat('a', $length - 8) . '"}';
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
