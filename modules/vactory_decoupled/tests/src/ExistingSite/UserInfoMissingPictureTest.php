<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\file\Entity\File;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The OAuth user infos of an account whose picture file was deleted.
 *
 * The user_picture field keeps the id of a deleted file. The user infos,
 * built into the claims of every OAuth token, must still be returned,
 * without avatar.
 *
 * @group vactory_decoupled
 */
class UserInfoMissingPictureTest extends ExistingSiteBase {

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
    $secret = $this->randomMachineName(24);
    $consumer = \Drupal::entityTypeManager()->getStorage('consumer')->create([
      'label' => 'VDUI test client',
      'client_id' => 'vdui_' . strtolower($this->randomMachineName(8)),
      'secret' => $secret,
      'confidential' => TRUE,
    ]);
    $consumer->save();
    $this->markEntityForCleanup($consumer);
    $response = \Drupal::httpClient()->post(rtrim(getenv('DTT_BASE_URL'), '/') . '/oauth/token', [
      'form_params' => [
        'grant_type' => 'password',
        'client_id' => $consumer->getClientId(),
        'client_secret' => $secret,
        'username' => $account->getAccountName(),
        'password' => $password,
      ],
      'http_errors' => FALSE,
      'verify' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    $token = json_decode((string) $response->getBody(), TRUE);
    $this->assertNotEmpty($token['access_token']);
    $claims = json_decode(base64_decode(strtr(explode('.', $token['access_token'])[1], '-_', '+/')), TRUE);
    $this->assertSame((string) $account->id(), (string) $claims['profile']['id']);
    $this->assertNull($claims['profile']['avatar']);
  }

}
