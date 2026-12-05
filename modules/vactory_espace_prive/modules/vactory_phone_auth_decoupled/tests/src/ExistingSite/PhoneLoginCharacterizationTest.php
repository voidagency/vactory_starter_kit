<?php

namespace Drupal\Tests\vactory_phone_auth_decoupled\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;

/**
 * Characterization of the phone number login on /oauth/token, over HTTP.
 *
 * The module means the password grant to accept a phone number
 * (field_telephone) as username (Redmine #72180, before simple_oauth 6).
 *
 * @group vactory_phone_auth_decoupled
 * @group vactory_auth_characterization
 */
class PhoneLoginCharacterizationTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_phone_auth_decoupled'];

  /**
   * Password of the test account.
   */
  private const PASSWORD = 'Test-Pass-72180!';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Phone login on; the site container is rebuilt with its repository.
    $this->modifyConfigValue('vactory_phone_auth_decoupled.settings', 'phone_auth_enable', 1);
    drupal_flush_all_caches();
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
   * Phone number, user name and email as username; wrong password refused.
   */
  public function testPhoneLogin(): void {
    $phone = '0' . random_int(600000000, 799999999);
    $account = $this->createUser([], NULL, FALSE, [
      'pass' => self::PASSWORD,
      'field_telephone' => $phone,
    ]);

    // On simple_oauth 5 the phone number is refused: the service provider
    // reads phone_auth_enable while the container is built and does not get
    // it, so simple_oauth's own repository stays (and it would then look the
    // account up by email, which user.auth does not accept).
    $by_phone = $this->passwordToken($phone, self::PASSWORD);
    $this->assertSame(400, $by_phone['status'], $by_phone['raw']);
    $this->assertSame(200, $this->passwordToken($account->getAccountName(), self::PASSWORD)['status']);
    $this->assertSame(400, $this->passwordToken($account->getEmail(), self::PASSWORD)['status']);
    $this->assertSame(400, $this->passwordToken($phone, 'wrong')['status']);
  }

}
