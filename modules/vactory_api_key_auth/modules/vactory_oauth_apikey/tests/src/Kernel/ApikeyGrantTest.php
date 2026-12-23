<?php

namespace Drupal\Tests\vactory_oauth_apikey\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\consumers\Entity\Consumer;
use Drupal\vactory_api_key_auth\Entity\ApiKey;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The "apikey" grant finds the account of a key (Redmine #71760).
 *
 * Keys are stored as fingerprints since 3.4.2: the grant used to look the key
 * up as stored, so it must compare fingerprints now. The front sends the same
 * key as before.
 *
 * @group vactory_api_key_auth
 */
#[RunTestsInSeparateProcesses]
class ApikeyGrantTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'image',
    'options',
    'path_alias',
    'serialization',
    'consumers',
    'simple_oauth',
    'simple_oauth_password_grant',
    'vactory_api_key_auth',
    'vactory_oauth_apikey',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('oauth2_token');
    $this->installSchema('system', ['sequences']);
  }

  /**
   * Returns the user ID the grant finds for a key, or NULL when refused.
   */
  protected function grantUser(string $key): ?string {
    $consumer = Consumer::create(['label' => 'Front', 'client_id' => 'front']);
    $consumer->save();
    $grant = $this->container->get('plugin.manager.oauth2_grant.processor')
      ->createInstance('apikey')
      ->getGrantType($consumer);
    $validate = new \ReflectionMethod($grant, 'validateUser');
    $request = (new ServerRequest('POST', '/oauth/token'))->withParsedBody(['grant_type' => 'apikey', 'apikey' => $key]);
    $client = $this->createMock('League\OAuth2\Server\Entities\ClientEntityInterface');
    try {
      $user = $validate->invoke($grant, $request, $client);
      return $user instanceof UserEntityInterface ? (string) $user->getIdentifier() : NULL;
    }
    catch (OAuthServerException) {
      return NULL;
    }
  }

  /**
   * The key sent by the front opens a session for its account.
   */
  public function testKeyFindsItsAccount(): void {
    $account = $this->createUser();
    $key = bin2hex(random_bytes(16));
    ApiKey::create([
      'id' => 'front',
      'label' => 'Front',
      'key' => $key,
      'user_uuid' => (int) $account->id(),
    ])->save();

    $this->assertSame((string) $account->id(), $this->grantUser($key));
    $this->assertNull($this->grantUser($key . 'x'), 'Wrong key.');
    $this->assertNull($this->grantUser(ApiKey::load('front')->key), 'The stored fingerprint is not a key.');

    $account->block()->save();
    $this->assertNull($this->grantUser($key), 'Blocked account.');
  }

}
