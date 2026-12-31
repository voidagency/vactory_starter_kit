<?php

namespace Drupal\Tests\vactory_decoupled_webform\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\recaptcha\ReCaptcha\RequestMethod\Drupal8Post;
use Drupal\webform\Entity\Webform;
use Drupal\webform\WebformInterface;
use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response as Psr7Response;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use ReCaptcha\ReCaptcha;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The reCAPTCHA token of a decoupled webform submission is verified once.
 *
 * The front posts the webform to /_webform. When the path is listed in
 * vactory_decoupled.settings:routes, JsonApiReCaptchaSubscriber verifies the
 * g-recaptcha-response token with Google; a reCAPTCHA element of the webform
 * verified it again, and Google refuses a token already verified: a valid
 * token was refused (400). The test posts through the HTTP kernel, as the
 * front does, with a fake Google that accepts each valid token once and
 * counts its calls. Redmine #73625.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\JsonApiReCaptchaSubscriber
 * @see vactory_decoupled_webform_captcha_alter()
 *
 * @group vactory_decoupled
 * @group vactory_decoupled_webform
 */
class WebformRecaptchaOnceTest extends ExistingSiteBase {

  /**
   * Settings changed by the test, restored in tearDown().
   *
   * @var array
   */
  protected $originalConfig = [];

  /**
   * Tokens the fake Google accepts, once each.
   *
   * @var string[]
   */
  protected $validTokens = [];

  /**
   * Tokens sent to the fake Google, in order.
   *
   * @var string[]
   */
  protected $googleCalls = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['recaptcha', 'captcha', 'vactory_decoupled_webform'] as $module) {
      if (!\Drupal::moduleHandler()->moduleExists($module)) {
        $this->markTestSkipped("$module is not installed on this site.");
      }
    }
    foreach (['vactory_decoupled.settings', 'recaptcha.settings'] as $name) {
      $this->originalConfig[$name] = \Drupal::config($name)->getRawData();
    }
    \Drupal::configFactory()->getEditable('recaptcha.settings')
      ->set('site_key', 'test-site-key')
      ->set('secret_key', 'test-secret')
      ->set('verify_hostname', FALSE)
      ->save();

    $client = new Client(['handler' => HandlerStack::create(fn(RequestInterface $request) => $this->google($request))]);
    $this->container->set('http_client', $client);
    $this->container->set('recaptcha.drupal8post', new Drupal8Post($client));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->originalConfig as $name => $data) {
      \Drupal::configFactory()->getEditable($name)->setData($data)->save();
    }
    parent::tearDown();
  }

  /**
   * Fake Google: a valid token succeeds once, then is a duplicate.
   */
  protected function google(RequestInterface $request): FulfilledPromise {
    $this->assertSame(ReCaptcha::SITE_VERIFY_URL, (string) $request->getUri());
    parse_str((string) $request->getBody(), $params);
    $token = $params['response'] ?? '';
    $this->googleCalls[] = $token;
    $position = array_search($token, $this->validTokens, TRUE);
    if ($position !== FALSE) {
      unset($this->validTokens[$position]);
      $body = ['success' => TRUE];
    }
    else {
      $body = ['success' => FALSE, 'error-codes' => ['timeout-or-duplicate']];
    }
    return new FulfilledPromise(new Psr7Response(200, ['Content-Type' => 'application/json'], json_encode($body)));
  }

  /**
   * Returns a new valid token, accepted once by the fake Google.
   */
  protected function validToken(): string {
    $token = 'valid-' . $this->randomMachineName(16);
    $this->validTokens[] = $token;
    return $token;
  }

  /**
   * Sets the protected paths (vactory_decoupled.settings:routes).
   */
  protected function protect(string $routes): void {
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->set('routes', $routes)
      ->save();
  }

  /**
   * Creates a webform with a name field and, optionally, a reCAPTCHA.
   */
  protected function createWebform(bool $captcha): WebformInterface {
    $elements = [
      'name' => [
        '#type' => 'textfield',
        '#title' => 'Name',
      ],
    ];
    if ($captcha) {
      $elements['captcha'] = [
        '#type' => 'captcha',
        '#captcha_type' => 'recaptcha/reCAPTCHA',
      ];
    }
    $webform = Webform::create([
      'id' => 'test_rc_' . strtolower($this->randomMachineName(8)),
      'title' => 'reCAPTCHA test',
      'elements' => Yaml::encode($elements),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);
    return $webform;
  }

  /**
   * Posts a webform to the decoupled submission route, as the front does.
   *
   * @return array
   *   The status, the body, the Google calls made by the request and the
   *   number of submissions of the webform.
   */
  protected function submit(WebformInterface $webform, string $path, ?string $token, array $query = []): array {
    $this->googleCalls = [];
    $params = [
      'webform_id' => $webform->id(),
      'in_draft' => 'false',
      'name' => 'Test',
    ];
    if ($token !== NULL) {
      $params['g-recaptcha-response'] = $token;
    }
    $query += ['_format' => 'json'];
    $request = Request::create($path . '?' . http_build_query($query), 'POST', $params);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertInstanceOf(Response::class, $response);
    \Drupal::messenger()->deleteAll();
    $submissions = \Drupal::entityTypeManager()->getStorage('webform_submission')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('webform_id', $webform->id())
      ->count()
      ->execute();
    return [
      'status' => $response->getStatusCode(),
      'body' => (string) $response->getContent(),
      'google' => count($this->googleCalls),
      'submissions' => (int) $submissions,
    ];
  }

  /**
   * The submission path, without and with a language prefix.
   */
  public static function paths(): array {
    return [
      'no prefix' => ['/_webform'],
      'fr prefix' => ['/fr/_webform'],
    ];
  }

  /**
   * Webform with reCAPTCHA, path protected: a valid token passes, once.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testCaptchaWebformProtectedPath(string $path): void {
    $this->protect('/_webform');
    $webform = $this->createWebform(TRUE);
    $token = $this->validToken();
    $result = $this->submit($webform, $path, $token);
    $this->assertSame(200, $result['status'], "Google calls: {$result['google']}: " . $result['body']);
    $this->assertSame(1, $result['google'], 'The token is verified once with Google.');
    $this->assertSame(1, $result['submissions']);

    // The same token again: Google refuses it, the submission is refused.
    $result = $this->submit($webform, $path, $token);
    $this->assertSame(403, $result['status'], 'Token replayed: ' . $result['body']);
    $this->assertSame(1, $result['google']);
    $this->assertSame(1, $result['submissions']);
  }

  /**
   * Webform with reCAPTCHA, path protected: no token or a bad one is refused.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testCaptchaWebformProtectedPathRefusals(string $path): void {
    $this->protect('/_webform');
    $webform = $this->createWebform(TRUE);
    $result = $this->submit($webform, $path, NULL);
    $this->assertSame(403, $result['status'], 'No token: ' . $result['body']);
    $this->assertSame(0, $result['google']);

    $result = $this->submit($webform, $path, '');
    $this->assertSame(403, $result['status'], 'Empty token: ' . $result['body']);
    $this->assertSame(0, $result['google']);

    $result = $this->submit($webform, $path, 'invalid-token');
    $this->assertSame(403, $result['status'], 'Invalid token: ' . $result['body']);
    $this->assertSame(1, $result['google']);

    // The subscriber verifies a valid token read from the query string; the
    // element reads the posted one, which is not the same: it verifies it
    // with Google instead of reusing the subscriber's result.
    $result = $this->submit($webform, $path, 'invalid-token', ['g-recaptcha-response' => $this->validToken()]);
    $this->assertSame(400, $result['status'], 'Other token posted: ' . $result['body']);
    $this->assertSame(2, $result['google']);
    $this->assertSame(0, $result['submissions']);
  }

  /**
   * Webform without reCAPTCHA, path protected: the subscriber protects it.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testWebformWithoutCaptchaProtectedPath(string $path): void {
    $this->protect('/_webform');
    $webform = $this->createWebform(FALSE);
    $result = $this->submit($webform, $path, $this->validToken());
    $this->assertSame(200, $result['status'], "Google calls: {$result['google']}: " . $result['body']);
    $this->assertSame(1, $result['google']);
    $this->assertSame(1, $result['submissions']);

    $result = $this->submit($webform, $path, NULL);
    $this->assertSame(403, $result['status'], 'No token: ' . $result['body']);

    $result = $this->submit($webform, $path, 'invalid-token');
    $this->assertSame(403, $result['status'], 'Invalid token: ' . $result['body']);
    $this->assertSame(1, $result['submissions']);
  }

  /**
   * Webform with reCAPTCHA, path not protected: the element verifies.
   *
   * @dataProvider paths
   */
  #[DataProvider('paths')]
  public function testCaptchaWebformUnprotectedPath(string $path): void {
    $this->protect('');
    $webform = $this->createWebform(TRUE);
    $result = $this->submit($webform, $path, $this->validToken());
    $this->assertSame(200, $result['status'], "Google calls: {$result['google']}: " . $result['body']);
    $this->assertSame(1, $result['google']);
    $this->assertSame(1, $result['submissions']);

    $result = $this->submit($webform, $path, NULL);
    $this->assertSame(400, $result['status'], 'No token: ' . $result['body']);
    $this->assertSame(0, $result['google']);

    $result = $this->submit($webform, $path, 'invalid-token');
    $this->assertSame(400, $result['status'], 'Invalid token: ' . $result['body']);
    $this->assertSame(1, $result['google']);
    $this->assertSame(1, $result['submissions']);
  }

}
