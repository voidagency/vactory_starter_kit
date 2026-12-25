<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_core\CoreCompat;

/**
 * POST /oauth/one-time-token and GET /oauth/one-time-token-check.
 *
 * The front exchanges a one-time login link (uid, timestamp, hash) for an
 * OAuth token. Missing or malformed parameters answered 500 instead of 401
 * (Redmine #72185).
 *
 * @group vactory_decoupled
 */
class OneTimeTokenTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'simple_oauth',
    'consumers',
  ];

  /**
   * The account of the one-time link.
   *
   * @var \Drupal\user\UserInterface
   */
  protected UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // No captcha in the test: the route is taken off the protected routes.
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    $this->setUpOauth();
    $this->account = $this->createUser();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * The parameters of a valid one-time login link.
   */
  protected function link(): array {
    $timestamp = \Drupal::time()->getRequestTime();
    return [
      'uid' => (string) $this->account->id(),
      'timestamp' => (string) $timestamp,
      'hash' => CoreCompat::userPassRehash($this->account, $timestamp),
    ];
  }

  /**
   * Posts to the one-time token route with the test client.
   */
  protected function tokenRequest(array $params): array {
    return $this->post('/oauth/one-time-token', $params + [
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
    ]);
  }

  /**
   * A valid link and client give a token.
   */
  public function testValidLinkGivesToken(): void {
    $response = $this->tokenRequest($this->link());
    $this->assertSame(200, $response['status'], json_encode($response['body']));
    $this->assertNotEmpty($response['body']['access_token'] ?? NULL);
  }

  /**
   * Missing or malformed link parameters answer 401, never 500.
   */
  public function testInvalidLinkParametersAnswer401(): void {
    $link = $this->link();
    $cases = [
      'without uid' => array_diff_key($link, ['uid' => 1]),
      'without timestamp' => array_diff_key($link, ['timestamp' => 1]),
      'without hash' => array_diff_key($link, ['hash' => 1]),
      'timestamp not a number' => ['timestamp' => 'abc'] + $link,
      'uid not a number' => ['uid' => 'abc'] + $link,
      'hash as a list' => ['hash' => ['x']] + $link,
      'wrong hash' => ['hash' => 'wrong'] + $link,
    ];
    foreach ($cases as $case => $params) {
      $response = $this->tokenRequest($params);
      $this->assertSame(401, $response['status'], $case . ': ' . json_encode($response['body']));
      $this->assertArrayNotHasKey('access_token', $response['body'], $case);
    }
  }

  /**
   * Missing, unknown or wrong client answers 401.
   */
  public function testInvalidClientAnswers401(): void {
    $link = $this->link();
    $cases = [
      'no parameter at all' => [],
      'without client' => $link,
      'unknown client' => [
        'client_id' => 'unknown-client',
        'client_secret' => 'x',
      ] + $link,
      'wrong secret' => [
        'client_id' => $this->clientId,
        'client_secret' => 'wrong',
      ] + $link,
    ];
    foreach ($cases as $case => $params) {
      $response = $this->post('/oauth/one-time-token', $params);
      $this->assertSame(401, $response['status'], $case . ': ' . json_encode($response['body']));
      $this->assertArrayNotHasKey('access_token', $response['body'], $case);
    }
  }

  /**
   * An account without password gets no token and no valid check.
   *
   * Such an account (created by an identity provider, or imported) logs in
   * another way. Same answer as a wrong hash. Redmine #73457.
   */
  public function testAccountWithoutPasswordRefused(): void {
    $with_password = $this->link();
    $account = User::create([
      'name' => $this->randomMachineName(),
      'mail' => $this->randomMachineName() . '@example.com',
      'status' => 1,
    ]);
    $account->save();
    $this->markEntityForCleanup($account);
    $this->assertSame('', (string) $account->getPassword());
    $this->account = $account;
    $link = $this->link();

    $response = $this->tokenRequest($link);
    $this->assertSame(401, $response['status'], json_encode($response['body']));
    $this->assertSame('one_time_login_failed', $response['body']['error'] ?? NULL);
    $this->assertArrayNotHasKey('access_token', $response['body']);
    $check = $this->bearerGet('/oauth/one-time-token-check?' . http_build_query($link), NULL);
    $this->assertSame(401, $check['status']);

    // Same answer as a wrong hash for an account that has a password.
    $wrong = $this->tokenRequest(['hash' => 'wrong'] + $with_password);
    $this->assertSame($wrong['body'], $response['body']);
  }

  /**
   * The check route answers 401 without parameters, 200 for a valid link.
   */
  public function testCheckRoute(): void {
    $this->assertSame(401, $this->bearerGet('/oauth/one-time-token-check', NULL)['status']);
    $query = http_build_query($this->link());
    $this->assertSame(200, $this->bearerGet('/oauth/one-time-token-check?' . $query, NULL)['status']);
  }

}
