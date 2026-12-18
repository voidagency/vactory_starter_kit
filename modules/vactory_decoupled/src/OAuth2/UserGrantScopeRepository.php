<?php

namespace Drupal\vactory_decoupled\OAuth2;

use Drupal\simple_oauth\Entities\ClientEntity;
use Drupal\simple_oauth\Entities\ScopeEntity;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Default scopes of the tokens issued to a user (password grant and the like).
 *
 * With simple_oauth 5, a token issued to a user always had the
 * "authenticated" role, plus the roles of its client. Simple_oauth 6 reads
 * the default scopes of a client only for client_credentials and
 * authorization_code: a password token requested without a scope has none,
 * and so no permission at all (Redmine #72212, drupal.org #3557748 and
 * #3555140).
 *
 * When such a token is requested without any scope, it gets the
 * "authenticated" scope and the default scopes of its client that allow
 * the grant. Simple_oauth 6 then intersects the permissions of these scopes
 * with those of the user: the token never gets more than the user has.
 *
 * Authorization code (the "drupal" provider of the front, preview from the
 * back office): the front asks for "openid" only, a scope that carries no
 * permission, and simple_oauth 6 then skips the default scopes of the
 * client. Such a token gets the scopes configured on its client: its
 * authorization code scopes, or else, as for the password grant, the
 * "authenticated" scope and the scopes of the client (field "scopes"), only
 * those enabled for authorization_code (Redmine #72974). Never a scope
 * derived from the roles of the user: what the token may do is what the
 * client was configured for, within what the user has. A request with a
 * scope that carries permissions is kept as is.
 */
class UserGrantScopeRepository implements ScopeRepositoryInterface {

  /**
   * Scope given to every token issued to a user, as simple_oauth 5 did.
   */
  public const AUTHENTICATED_SCOPE = 'authenticated';

  /**
   * Grants for which simple_oauth 6 applies the default scopes of the client.
   *
   * A refresh keeps the scopes of the refreshed token; one without scope
   * (issued before this fix) gets the scopes of a new login.
   */
  private const OWN_DEFAULTS = [
    'client_credentials',
    'authorization_code',
  ];

  /**
   * Constructs the decorator.
   *
   * @param \League\OAuth2\Server\Repositories\ScopeRepositoryInterface $inner
   *   The decorated scope repository.
   */
  public function __construct(
    protected ScopeRepositoryInterface $inner,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getScopeEntityByIdentifier(string $identifier): ?ScopeEntityInterface {
    return $this->inner->getScopeEntityByIdentifier($identifier);
  }

  /**
   * {@inheritdoc}
   */
  public function finalizeScopes(array $scopes, string $grantType, ClientEntityInterface $clientEntity, ?string $userIdentifier = NULL, ?string $authCodeId = NULL): array {
    $finalized = $this->inner->finalizeScopes($scopes, $grantType, $clientEntity, $userIdentifier, $authCodeId);
    if ($grantType === 'authorization_code') {
      return $this->authorizationCodeScopes($finalized, $clientEntity, $userIdentifier);
    }
    // Only an empty request gets the defaults: requested scopes that the
    // decorated repository reduced to nothing are never widened.
    if ($scopes || $finalized || $userIdentifier === NULL || in_array($grantType, self::OWN_DEFAULTS, TRUE)) {
      return $finalized;
    }
    return $this->defaultScopes($grantType, $clientEntity);
  }

  /**
   * Returns the "authenticated" scope and the client defaults for the grant.
   *
   * @return \League\OAuth2\Server\Entities\ScopeEntityInterface[]
   *   The scopes, keyed by identifier.
   */
  protected function defaultScopes(string $grant_type, ClientEntityInterface $client_entity): array {
    $defaults = [];
    $authenticated = $this->inner->getScopeEntityByIdentifier(self::AUTHENTICATED_SCOPE);
    if ($authenticated) {
      $defaults[$authenticated->getIdentifier()] = $authenticated;
    }
    $consumer = $client_entity instanceof ClientEntity ? $client_entity->getDrupalEntity() : NULL;
    if (!$consumer || !$consumer->hasField('scopes')) {
      return $defaults;
    }
    foreach ($consumer->get('scopes')->getScopes() as $scope) {
      if ($scope->isGrantTypeEnabled($grant_type)) {
        $defaults[$scope->getName()] = new ScopeEntity($scope);
      }
    }
    return $defaults;
  }

  /**
   * Completes an authorization code token whose scopes carry no permission.
   *
   * The OpenID Connect scopes ("openid", "profile"...) are not oauth2_scope
   * entities and give no permission. Only then, the token gets the
   * authorization code scopes of its client or, when it has none, the
   * "authenticated" scope and the scopes of the client (defaultScopes()).
   * Only scopes enabled for authorization_code are added, as simple_oauth
   * requires of any scope of such a token.
   *
   * @return \League\OAuth2\Server\Entities\ScopeEntityInterface[]
   *   The finalized scopes, completed when they carry no permission.
   */
  protected function authorizationCodeScopes(array $finalized, ClientEntityInterface $client_entity, ?string $user_identifier): array {
    if ($user_identifier === NULL) {
      return $finalized;
    }
    foreach ($finalized as $scope) {
      if ($scope instanceof ScopeEntity) {
        return $finalized;
      }
    }
    $consumer = $client_entity instanceof ClientEntity ? $client_entity->getDrupalEntity() : NULL;
    $added = [];
    if ($consumer && $consumer->hasField('authorization_code_scopes')) {
      foreach ($consumer->get('authorization_code_scopes')->getScopes() as $scope) {
        $added[$scope->getName()] = new ScopeEntity($scope);
      }
    }
    $added = $added ?: $this->defaultScopes('authorization_code', $client_entity);
    foreach ($added as $name => $scope) {
      if ($scope instanceof ScopeEntity && $scope->getScopeObject()->isGrantTypeEnabled('authorization_code')) {
        $finalized[$name] = $scope;
      }
    }
    return $finalized;
  }

}
