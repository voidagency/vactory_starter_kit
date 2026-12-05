<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\file\Entity\File;

/**
 * The OAuth user infos of an account whose picture file was deleted.
 *
 * The user_picture field keeps the id of a deleted file. The user infos,
 * built into the claims of every OAuth token, must still be returned,
 * without avatar.
 *
 * @group vactory_decoupled
 */
class UserInfoMissingPictureTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Signing keys and client of the test: the site may have none (CI).
    $this->setUpOauth();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * A token is issued for an account whose picture file is gone.
   */
  public function testDeletedPictureFile(): void {
    $this->assertTrue(user_picture_enabled(), 'The user picture field exists on the site.');

    file_put_contents('public://vdui-avatar.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $file = File::create([
      'uri' => 'public://vdui-avatar.png',
      'filename' => 'vdui-avatar.png',
    ]);
    $file->setPermanent();
    $file->save();
    $account = $this->createUser();
    $password = $account->passRaw;
    $account->set('user_picture', ['target_id' => $file->id()])->save();
    // The file is deleted, the field still holds its id.
    $file->delete();
    $account = \Drupal::entityTypeManager()->getStorage('user')->loadUnchanged($account->id());
    $this->assertFalse($account->get('user_picture')->isEmpty());
    $this->assertNull($account->get('user_picture')->entity);

    // The front logs in through the password grant: the user infos are
    // built into the claims of the token.
    $response = $this->passwordToken($account->getAccountName(), $password);
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertNotEmpty($response['body']['access_token']);
    $claims = json_decode(base64_decode(strtr(explode('.', $response['body']['access_token'])[1], '-_', '+/')), TRUE);
    $this->assertSame((string) $account->id(), (string) $claims['profile']['id']);
    $this->assertNull($claims['profile']['avatar']);
  }

}
