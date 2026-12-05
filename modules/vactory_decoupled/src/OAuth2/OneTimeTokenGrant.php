<?php

namespace Drupal\vactory_decoupled\OAuth2;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Grant\PasswordGrant;

/**
 * Password grant that issues tokens for an account already verified.
 *
 * Used by /oauth/one-time-token, which checks a one-time login link instead
 * of a password, then needs the tokens the password grant would issue.
 */
class OneTimeTokenGrant extends PasswordGrant {

  /**
   * Issues an access token and its refresh token.
   *
   * @param \DateInterval $access_token_ttl
   *   Lifetime of the access token.
   * @param \League\OAuth2\Server\Entities\ClientEntityInterface $client
   *   The client.
   * @param string $user_identifier
   *   The user id.
   * @param \League\OAuth2\Server\Entities\ScopeEntityInterface[] $scopes
   *   The scopes.
   *
   * @return array
   *   [access token, refresh token or NULL].
   */
  public function issueTokens(\DateInterval $access_token_ttl, ClientEntityInterface $client, string $user_identifier, array $scopes): array {
    $access_token = $this->issueAccessToken($access_token_ttl, $client, $user_identifier, $scopes);
    return [$access_token, $this->issueRefreshToken($access_token)];
  }

}
