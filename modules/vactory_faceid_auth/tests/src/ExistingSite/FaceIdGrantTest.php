<?php

namespace Drupal\Tests\vactory_faceid_auth\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;

/**
 * The faceid grant on /oauth/token, over HTTP.
 *
 * With simple_oauth 6 the grant plugins are only built with their services
 * when they declare ContainerFactoryPluginInterface (Redmine #72180).
 *
 * @group vactory_faceid_auth
 * @group vactory_auth_characterization
 */
class FaceIdGrantTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_faceid_auth', 'vactory_oauth_apikey'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    drupal_flush_all_caches();
    $this->setUpOauth(['faceid', 'refresh_token']);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * A token for the face id of the account; a wrong one is refused.
   */
  public function testFaceIdToken(): void {
    $face_id = $this->randomMachineName(32);
    $account = $this->createUser([], NULL, FALSE, ['face_id' => $face_id]);
    $form = [
      'grant_type' => 'faceid',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'user_uuid' => $account->uuid(),
    ];

    $token = $this->post('/oauth/token', $form + ['face_id' => $face_id]);
    $this->assertSame(200, $token['status'], $token['raw']);
    $this->assertNotEmpty($token['body']['access_token']);

    $wrong = $this->post('/oauth/token', $form + ['face_id' => 'wrong']);
    $this->assertSame(400, $wrong['status'], $wrong['raw']);
  }

  /**
   * The grant plugins are built by the plugin manager.
   */
  public function testGrantPlugins(): void {
    $manager = \Drupal::service('plugin.manager.oauth2_grant.processor');
    foreach (['faceid', 'apikey'] as $id) {
      $this->assertNotNull($manager->createInstance($id), $id);
    }
  }

}
