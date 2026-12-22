<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\UserInterface;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Symfony\Component\HttpFoundation\Request;

/**
 * Google login of the decoupled front: the account gets its profile picture.
 *
 * Runs the site's authentication provider on a request with
 * "X-Auth-Provider: google"; only the HTTP calls to Google (tokeninfo,
 * userinfo and the picture) are answered by a double. GOOGLE_CLIENT_ID is
 * set for the test: without it, the token is refused (Redmine #71742).
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class SocialPictureTest extends VactoryExistingSiteBase {

  /**
   * Settings of the site, restored after the test.
   *
   * @var array
   */
  protected $originalSettings;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalSettings = Settings::getAll();
    new Settings(['GOOGLE_CLIENT_ID' => 'client-test'] + $this->originalSettings);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    new Settings($this->originalSettings);
    parent::tearDown();
  }

  /**
   * The new account has the downloaded picture, saved as _<id>.jpg.
   */
  public function testGoogleAccountPicture(): void {
    $id = 'g' . strtolower($this->randomMachineName(10));
    $mail = $id . '@example.com';
    $png = file_get_contents(DRUPAL_ROOT . '/core/misc/druplicon.png');
    $mock = new MockHandler([
      new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'aud' => 'client-test',
      ])),
      new Response(200, ['Content-Type' => 'application/json'], json_encode([
        'sub' => $id,
        'email' => $mail,
        'email_verified' => TRUE,
        'picture' => 'https://lh3.example.com/' . $id . '.png',
      ])),
      new Response(200, ['Content-Type' => 'image/png'], $png),
    ]);
    $this->container->set('http_client', new Client(['handler' => HandlerStack::create($mock)]));

    $request = Request::create('/api/test');
    $request->headers->set('X-Auth-Provider', 'google');
    $request->headers->set('Authorization', 'Bearer token-' . $id);
    $account = $this->container->get('simple_oauth.authentication.simple_oauth')->authenticate($request);

    $this->assertInstanceOf(UserInterface::class, $account);
    $this->markEntityForCleanup($account);
    $this->assertSame($mail, $account->getEmail());
    $file = $account->get('user_picture')->entity;
    $this->assertNotNull($file, 'The account has a picture.');
    $this->markEntityForCleanup($file);
    $this->assertStringEndsWith('/_' . $id . '.jpg', $file->getFileUri());
    $this->assertSame($png, file_get_contents($file->getFileUri()));
    $this->assertSame(0, $mock->count(), 'Tokeninfo, userinfo and picture fetched.');
  }

}
