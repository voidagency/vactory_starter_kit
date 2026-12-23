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

    // simple_oauth 5 refused the phone number and the email (Redmine
    // #72184): the repository of simple_oauth_password_grant, extended by the
    // module, accepts both.
    $by_phone = $this->passwordToken($phone, self::PASSWORD);
    $this->assertSame(200, $by_phone['status'], $by_phone['raw']);
    $this->assertSame(200, $this->passwordToken($account->getAccountName(), self::PASSWORD)['status']);
    $this->assertSame(200, $this->passwordToken($account->getEmail(), self::PASSWORD)['status']);
    $this->assertSame(400, $this->passwordToken($phone, 'wrong')['status']);
  }

  /**
   * A numeric user name wins over the same number used as a phone.
   */
  public function testNumericUserNameNotTakenByPhone(): void {
    $number = '0' . random_int(600000000, 799999999);
    $owner = $this->createUser([], $number, FALSE, ['pass' => self::PASSWORD]);
    $this->createUser([], NULL, FALSE, [
      'pass' => self::PASSWORD,
      'field_telephone' => $number,
    ]);

    $token = $this->passwordToken($number, self::PASSWORD);
    $this->assertSame(200, $token['status'], $token['raw']);
    $this->assertSame((string) $owner->id(), (string) $this->tokenSubject($token['body']['access_token']));
  }

  /**
   * A phone number held by two accounts logs nobody in.
   */
  public function testSharedPhoneRefused(): void {
    $phone = '0' . random_int(600000000, 799999999);
    foreach ([1, 2] as $i) {
      $this->createUser([], NULL, FALSE, [
        'pass' => self::PASSWORD,
        'field_telephone' => $phone,
      ]);
    }
    $token = $this->passwordToken($phone, self::PASSWORD);
    $this->assertSame(400, $token['status'], $token['raw']);
    $this->assertSame('invalid_grant', $token['body']['error']);
  }

  /**
   * The account id (sub) of an access token.
   */
  private function tokenSubject(string $jwt): string {
    $claims = json_decode(base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/')), TRUE);
    return (string) $claims['sub'];
  }

}
