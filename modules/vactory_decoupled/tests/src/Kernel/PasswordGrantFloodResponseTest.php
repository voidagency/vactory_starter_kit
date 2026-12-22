<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Tests\simple_oauth_password_grant\Kernel\AuthorizedRequestBase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The password grant answers the same way for any name (Redmine #73030).
 *
 * Patch of the profile on simple_oauth_password_grant: after the allowed
 * number of failures, a name without an active account is blocked like an
 * account. Without it, only existing accounts were answered
 * "flood_user_blocked", which told them apart. Requests go through the token
 * route of simple_oauth, as the front sends them.
 *
 * @group vactory_decoupled
 */
class PasswordGrantFloodResponseTest extends AuthorizedRequestBase {

  /**
   * Failures allowed per account.
   */
  private const USER_LIMIT = 3;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // High IP limit: only the per-account control is measured.
    $this->config('user.flood')
      ->set('ip_limit', 1000)
      ->set('user_limit', self::USER_LIMIT)
      ->save();
  }

  /**
   * A name without an account is blocked like an account, with any case.
   */
  public function testUnknownNameBlockedLikeAccount(): void {
    $account = $this->failUntilBlocked($this->user->getAccountName());
    $unknown = $this->failUntilBlocked('no-such-account');
    $this->assertSame([Response::HTTP_FORBIDDEN, 'flood_user_blocked'], $account);
    $this->assertSame($account, $unknown);
    // The count does not restart with another case of the same name.
    $this->assertSame($account, $this->summary($this->requestToken('NO-SUCH-Account', 'wrong-password')));
  }

  /**
   * A blocked account is answered like a name without an account.
   */
  public function testBlockedAccountBlockedLikeAccount(): void {
    $blocked = $this->drupalCreateUser();
    $blocked->block()->save();
    $account = $this->failUntilBlocked($this->user->getAccountName());
    $this->assertSame($account, $this->failUntilBlocked($blocked->getAccountName()));
  }

  /**
   * Before the limit, every name gets the same refusal.
   */
  public function testRefusalBeforeLimitIsTheSame(): void {
    $account = $this->summary($this->requestToken($this->user->getAccountName(), 'wrong-password'));
    $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $account);
    $this->assertSame($account, $this->summary($this->requestToken('no-such-account', 'wrong-password')));
  }

  /**
   * The right password still works below the limit.
   */
  public function testRightPasswordStillAccepted(): void {
    $this->requestToken($this->user->getAccountName(), 'wrong-password');
    $response = $this->requestToken($this->user->getAccountName(), $this->password);
    $this->assertValidTokenResponse($response, TRUE);
  }

  /**
   * Fails USER_LIMIT times, then returns the answer to one more attempt.
   */
  private function failUntilBlocked(string $name): array {
    for ($i = 0; $i < self::USER_LIMIT; $i++) {
      $this->assertSame([Response::HTTP_BAD_REQUEST, 'invalid_grant'], $this->summary($this->requestToken($name, 'wrong-password')));
    }
    return $this->summary($this->requestToken($name, 'wrong-password'));
  }

  /**
   * Requests a token with the password grant.
   */
  private function requestToken(string $name, string $password): Response {
    $request = Request::create($this->url->toString(), 'POST', [
      'grant_type' => 'password',
      'client_id' => $this->client->getClientId(),
      'client_secret' => $this->clientSecret,
      'username' => $name,
      'password' => $password,
    ]);
    return $this->httpKernel->handle($request);
  }

  /**
   * Status code and OAuth error code of a response.
   */
  private function summary(Response $response): array {
    return [$response->getStatusCode(), json_decode((string) $response->getContent(), TRUE)['error'] ?? NULL];
  }

}
