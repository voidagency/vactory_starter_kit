<?php

namespace Drupal\Tests\vactory_decoupled\Unit\OAuth2;

use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entities\ClientEntity;
use Drupal\simple_oauth\Entities\ScopeEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Plugin\Field\FieldType\Oauth2ScopeReferenceItemListInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\OAuth2\UserGrantScopeRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Default scopes of the user tokens (Redmine #72212, #72974).
 *
 * @coversDefaultClass \Drupal\vactory_decoupled\OAuth2\UserGrantScopeRepository
 * @group vactory_decoupled
 */
class UserGrantScopeRepositoryTest extends UnitTestCase {

  /**
   * A request without scope gets the "authenticated" scope.
   */
  public function testEmptyRequestGetsAuthenticated(): void {
    $authenticated = $this->scope(UserGrantScopeRepository::AUTHENTICATED_SCOPE);
    $repository = new UserGrantScopeRepository($this->inner([], $authenticated));

    $finalized = $repository->finalizeScopes([], 'password', $this->createMock(ClientEntityInterface::class), '5');
    $this->assertSame([UserGrantScopeRepository::AUTHENTICATED_SCOPE => $authenticated], $finalized);
  }

  /**
   * Requested scopes reduced to nothing are not widened to the defaults.
   */
  public function testReducedRequestIsNotWidened(): void {
    $authenticated = $this->scope(UserGrantScopeRepository::AUTHENTICATED_SCOPE);
    $repository = new UserGrantScopeRepository($this->inner([], $authenticated));

    $finalized = $repository->finalizeScopes([$this->scope('editor')], 'password', $this->createMock(ClientEntityInterface::class), '5');
    $this->assertSame([], $finalized);
  }

  /**
   * Authorization code, "openid" only, client without scopes: authenticated.
   *
   * Nothing comes from the roles of the user (an administrator included):
   * the repository does not even read them.
   */
  public function testAuthorizationCodeClientWithoutScopes(): void {
    $openid = $this->scope('openid');
    $repository = $this->authenticatedRepository([$openid]);

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $this->client([], []), '1', 'code');
    $this->assertSame(['openid', 'authenticated'], $this->identifiers($finalized));
  }

  /**
   * Client with a role scope: authenticated and that scope.
   *
   * A scope of the client without the authorization_code grant is left out.
   */
  public function testAuthorizationCodeClientScopes(): void {
    $openid = $this->scope('openid');
    $repository = $this->authenticatedRepository([$openid]);
    $client = $this->client([], [
      $this->drupalScope('editor', ['authorization_code', 'refresh_token']),
      $this->drupalScope('password_only', ['password']),
    ]);

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $client, '5', 'code');
    $this->assertSame(['openid', 'authenticated', 'editor'], $this->identifiers($finalized));
    $this->assertInstanceOf(ScopeEntity::class, $finalized['editor']);
  }

  /**
   * The authorization code scopes of the client replace its other scopes.
   *
   * One of them without the authorization_code grant is left out.
   */
  public function testAuthorizationCodeClientAuthorizationCodeScopes(): void {
    $openid = $this->scope('openid');
    $repository = $this->authenticatedRepository([$openid]);
    $client = $this->client(
      [
        $this->drupalScope('reader', ['authorization_code']),
        $this->drupalScope('password_only', ['password']),
      ],
      [$this->drupalScope('editor', ['authorization_code'])],
    );

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $client, '5', 'code');
    $this->assertSame(['openid', 'reader'], $this->identifiers($finalized));
  }

  /**
   * Authorization code with a scope that carries permissions: unchanged.
   */
  public function testAuthorizationCodeRequestedScopeUnchanged(): void {
    $openid = $this->scope('openid');
    $requested = new ScopeEntity($this->drupalScope('authenticated', ['authorization_code']));
    $repository = new UserGrantScopeRepository($this->inner([$openid, $requested], $this->scope('unused')));
    $client = $this->client([], [$this->drupalScope('editor', ['authorization_code'])]);

    $finalized = $repository->finalizeScopes([$openid, $requested], 'authorization_code', $client, '5', 'code');
    $this->assertSame([$openid, $requested], $finalized);
  }

  /**
   * Client credentials with "openid" only: unchanged (simple_oauth's).
   */
  public function testClientCredentialsUnchanged(): void {
    $openid = $this->scope('openid');
    $repository = $this->authenticatedRepository([$openid]);
    $client = $this->client([], [$this->drupalScope('editor', ['client_credentials'])]);

    $finalized = $repository->finalizeScopes([$openid], 'client_credentials', $client, '5');
    $this->assertSame([$openid], $finalized);
  }

  /**
   * Authorization code with "openid" only, but no user: nothing is added.
   */
  public function testAuthorizationCodeWithoutUserUnchanged(): void {
    $openid = $this->scope('openid');
    $repository = $this->authenticatedRepository([$openid]);

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $this->client([], []));
    $this->assertSame([$openid], $finalized);
  }

  /**
   * Builds the repository: "authenticated" exists, enabled for the grants.
   */
  private function authenticatedRepository(array $finalized): UserGrantScopeRepository {
    $authenticated = new ScopeEntity($this->drupalScope(UserGrantScopeRepository::AUTHENTICATED_SCOPE, [
      'authorization_code',
      'password',
      'refresh_token',
    ]));
    return new UserGrantScopeRepository($this->inner($finalized, $authenticated));
  }

  /**
   * Builds a client entity and its consumer.
   *
   * @param \Drupal\simple_oauth\Oauth2ScopeInterface[] $authorization_code_scopes
   *   Authorization code scopes of the consumer.
   * @param \Drupal\simple_oauth\Oauth2ScopeInterface[] $scopes
   *   Scopes of the consumer (field "scopes").
   */
  private function client(array $authorization_code_scopes, array $scopes): ClientEntity {
    $fields = [
      'authorization_code_scopes' => $authorization_code_scopes,
      'scopes' => $scopes,
    ];
    $consumer = $this->createMock(Consumer::class);
    $consumer->method('hasField')->willReturnCallback(fn($name) => isset($fields[$name]));
    $consumer->method('get')->willReturnCallback(function ($name) use ($fields) {
      $list = $this->createMock(Oauth2ScopeReferenceItemListInterface::class);
      $list->method('getScopes')->willReturn($fields[$name]);
      return $list;
    });
    $client = $this->createMock(ClientEntity::class);
    $client->method('getDrupalEntity')->willReturn($consumer);
    return $client;
  }

  /**
   * Builds a scope (oauth2_scope) enabled for the given grants.
   */
  private function drupalScope(string $name, array $grants): Oauth2Scope {
    $scope = $this->createMock(Oauth2Scope::class);
    $scope->method('getName')->willReturn($name);
    $scope->method('isGrantTypeEnabled')->willReturnCallback(fn($grant) => in_array($grant, $grants, TRUE));
    $scope->method('getCacheContexts')->willReturn([]);
    $scope->method('getCacheTags')->willReturn([]);
    $scope->method('getCacheMaxAge')->willReturn(-1);
    return $scope;
  }

  /**
   * Identifiers of the scopes, in order.
   */
  private function identifiers(array $scopes): array {
    return array_values(array_map(fn(ScopeEntityInterface $scope) => $scope->getIdentifier(), $scopes));
  }

  /**
   * Builds a scope.
   */
  private function scope(string $identifier): ScopeEntityInterface {
    $scope = $this->createMock(ScopeEntityInterface::class);
    $scope->method('getIdentifier')->willReturn($identifier);
    return $scope;
  }

  /**
   * Builds the decorated repository: it finalizes to $finalized.
   */
  private function inner(array $finalized, ScopeEntityInterface $authenticated): ScopeRepositoryInterface {
    $inner = $this->createMock(ScopeRepositoryInterface::class);
    $inner->method('finalizeScopes')->willReturn($finalized);
    $inner->method('getScopeEntityByIdentifier')->willReturn($authenticated);
    return $inner;
  }

}
