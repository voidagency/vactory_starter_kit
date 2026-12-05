<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\file\FileInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Profile picture of a Google / Facebook account (decoupled login).
 *
 * Runs SimpleOauthAuthenticationProvider::socialPicture() with the real
 * services: the user manager downloads the picture into a file entity.
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class SocialPictureTest extends VactoryExistingSiteBase {

  /**
   * The picture is downloaded and saved as a file named _<id>.jpg.
   */
  public function testSocialPicture(): void {
    $provider = $this->container->get('simple_oauth.authentication.simple_oauth');
    $reflection = new \ReflectionObject($provider);
    $manager = $reflection->getProperty('userManager');
    $manager->setAccessible(TRUE);
    $manager->setValue($provider, $this->container->get('vactory_decoupled.user_manager'));
    $method = $reflection->getMethod('socialPicture');
    $method->setAccessible(TRUE);

    $id = 'test' . $this->randomMachineName(8);
    $file = $method->invoke($provider, $this->baseUrl . '/core/misc/druplicon.png', $id);

    $this->assertInstanceOf(FileInterface::class, $file);
    $this->markEntityForCleanup($file);
    $this->assertStringEndsWith('/_' . $id . '.jpg', $file->getFileUri());
    $this->assertFileExists($file->getFileUri());
  }

}
