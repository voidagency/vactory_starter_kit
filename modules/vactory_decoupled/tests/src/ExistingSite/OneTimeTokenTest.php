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
 * (Redmine #72185). Failed attempts of both routes are limited as the login
 * of core (Redmine #73457).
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
    $this->clearFlood();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->clearFlood();
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * Removes the failures counted on the routes, by this test or another one.
   */
  protected function clearFlood(): void {
    $database = \Drupal::database();
    if ($database->schema()->tableExists('flood')) {
      $database->delete('flood')
        ->condition('event', $database->escapeLike('vactory_decoupled.one_time_token') . '%', 'LIKE')
        ->execute();
    }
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
   * The 6th attempt after 5 failures on an account answers 429.
   *
   * Even with a valid link, on both routes, with the limit of core's login
   * (user.flood: user_limit, 5 by default).
   */
  public function testAccountLimit(): void {
    $link = $this->link();
    for ($i = 1; $i <= 5; $i++) {
      $response = $this->tokenRequest(['hash' => 'wrong-' . $i] + $link);
      $this->assertSame(401, $response['status'], $i . ': ' . json_encode($response['body']));
    }
    $response = $this->tokenRequest($link);
    $this->assertSame(429, $response['status'], json_encode($response['body']));
    $this->assertSame('too_many_attempts', $response['body']['error'] ?? NULL);
    $this->assertArrayNotHasKey('access_token', $response['body']);
    $this->assertArrayNotHasKey('retry_after', $response['body']);
    $check = $this->bearerGet('/oauth/one-time-token-check?' . http_build_query($link), NULL);
    $this->assertSame(429, $check['status']);

    // Another account is not blocked.
    $this->account = $this->createUser();
    $this->assertSame(200, $this->tokenRequest($this->link())['status']);
  }

  /**
   * Failures on the check route count for the token route.
   */
  public function testCheckFailuresCounted(): void {
    $link = $this->link();
    for ($i = 1; $i <= 5; $i++) {
      $check = $this->bearerGet('/oauth/one-time-token-check?' . http_build_query(['hash' => 'wrong'] + $link), NULL);
      $this->assertSame(401, $check['status'], (string) $i);
    }
    $this->assertSame(429, $this->tokenRequest($link)['status']);
  }

  /**
   * An unknown account gets the same answers as an existing one.
   *
   * The limit does not tell which accounts exist.
   */
  public function testUnknownAccountCountedAlike(): void {
    $link = ['uid' => '987654321'] + $this->link();
    for ($i = 1; $i <= 5; $i++) {
      $this->assertSame(401, $this->tokenRequest($link)['status'], (string) $i);
    }
    $response = $this->tokenRequest($link);
    $this->assertSame(429, $response['status']);
    $this->assertSame('too_many_attempts', $response['body']['error'] ?? NULL);
  }

  /**
   * Failures on many accounts from one IP address are not limited.
   *
   * These routes are called by the server of the front, for all its
   * visitors: by default, failures are counted by account only (the count by
   * address, off by default, is covered by OneTimeTokenFloodTest). 60
   * failures, with a lowered user.flood ip_limit: the link still works.
   */
  public function testNoIpLimitByDefault(): void {
    $this->modifyConfigValue('user.flood', 'ip_limit', 3);
    for ($uid = 987654000; $uid < 987654060; $uid++) {
      $this->assertSame(401, $this->tokenRequest(['uid' => (string) $uid] + $this->link())['status'], (string) $uid);
    }
    $response = $this->tokenRequest($this->link());
    $this->assertSame(200, $response['status'], json_encode($response['body']));
  }

  /**
   * A success clears the failures of the account.
   */
  public function testSuccessClearsAccountFailures(): void {
    for ($round = 1; $round <= 2; $round++) {
      for ($i = 1; $i <= 4; $i++) {
        $this->assertSame(401, $this->tokenRequest(['hash' => 'wrong'] + $this->link())['status'], $round . '.' . $i);
      }
      $response = $this->tokenRequest($this->link());
      $this->assertSame(200, $response['status'], $round . ': ' . json_encode($response['body']));
    }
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
