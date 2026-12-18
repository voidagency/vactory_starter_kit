<?php

namespace Drupal\Tests\vactory_decoupled\Unit\OAuth2;

use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\simple_oauth\Entities\ScopeEntity;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Oauth2ScopeProviderInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\user\UserInterface;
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
    $repository = $this->repository($this->inner([], $authenticated));

    $finalized = $repository->finalizeScopes([], 'password', $this->createMock(ClientEntityInterface::class), '5');
    $this->assertSame([UserGrantScopeRepository::AUTHENTICATED_SCOPE => $authenticated], $finalized);
  }

  /**
   * Requested scopes reduced to nothing are not widened to the defaults.
   */
  public function testReducedRequestIsNotWidened(): void {
    $authenticated = $this->scope(UserGrantScopeRepository::AUTHENTICATED_SCOPE);
    $repository = $this->repository($this->inner([], $authenticated));

    $finalized = $repository->finalizeScopes([$this->scope('editor')], 'password', $this->createMock(ClientEntityInterface::class), '5');
    $this->assertSame([], $finalized);
  }

  /**
   * Authorization code, "openid" only: "authenticated" and the user's roles.
   *
   * Only role scopes enabled for authorization_code are listed by the
   * provider; among them, the scope of a role the user does not have and an
   * umbrella scope are left out.
   */
  public function testAuthorizationCodeOpenidGetsUserRoleScopes(): void {
    $openid = $this->scope('openid');
    $authenticated = $this->drupalScope('authenticated', 'authenticated');
    $editor = $this->drupalScope('editor', 'editor');
    $other = $this->drupalScope('other_role', 'other_role');
    $umbrella = $this->drupalScope('editor_umbrella', 'editor', TRUE);
    $repository = $this->repository(
      $this->inner([$openid], $this->scope('unused')),
      [$authenticated, $editor, $other, $umbrella],
      ['authenticated', 'editor'],
    );

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $this->createMock(ClientEntityInterface::class), '5', 'code');
    $this->assertSame(['openid', 'authenticated', 'editor'], array_map(fn($scope) => $scope->getIdentifier(), array_values($finalized)));
    $this->assertInstanceOf(ScopeEntity::class, $finalized['editor']);
  }

  /**
   * Authorization code with a scope that carries permissions: unchanged.
   */
  public function testAuthorizationCodeRequestedScopeUnchanged(): void {
    $openid = $this->scope('openid');
    $requested = new ScopeEntity($this->drupalScope('authenticated', 'authenticated'));
    $repository = $this->repository(
      $this->inner([$openid, $requested], $this->scope('unused')),
      [$this->drupalScope('editor', 'editor')],
      ['authenticated', 'editor'],
    );

    $finalized = $repository->finalizeScopes([$openid, $requested], 'authorization_code', $this->createMock(ClientEntityInterface::class), '5', 'code');
    $this->assertSame([$openid, $requested], $finalized);
  }

  /**
   * Client credentials with "openid" only: unchanged (simple_oauth's).
   */
  public function testClientCredentialsUnchanged(): void {
    $openid = $this->scope('openid');
    $repository = $this->repository(
      $this->inner([$openid], $this->scope(UserGrantScopeRepository::AUTHENTICATED_SCOPE)),
      [$this->drupalScope('editor', 'editor')],
      ['authenticated', 'editor'],
    );

    $finalized = $repository->finalizeScopes([$openid], 'client_credentials', $this->createMock(ClientEntityInterface::class), '5');
    $this->assertSame([$openid], $finalized);
  }

  /**
   * Authorization code with "openid" only, but no user: nothing is added.
   */
  public function testAuthorizationCodeWithoutUserUnchanged(): void {
    $openid = $this->scope('openid');
    $repository = $this->repository(
      $this->inner([$openid], $this->scope(UserGrantScopeRepository::AUTHENTICATED_SCOPE)),
      [$this->drupalScope('authenticated', 'authenticated')],
      ['authenticated'],
    );

    $finalized = $repository->finalizeScopes([$openid], 'authorization_code', $this->createMock(ClientEntityInterface::class));
    $this->assertSame([$openid], $finalized);
  }

  /**
   * Builds the repository around the decorated one.
   *
   * @param \League\OAuth2\Server\Repositories\ScopeRepositoryInterface $inner
   *   The decorated repository.
   * @param \Drupal\simple_oauth\Oauth2ScopeInterface[] $authorization_code_scopes
   *   Scopes enabled for authorization_code; one named "authenticated" is
   *   also found by name.
   * @param string[] $roles
   *   Roles of the user 5.
   */
  private function repository(ScopeRepositoryInterface $inner, array $authorization_code_scopes = [], array $roles = []): UserGrantScopeRepository {
    $provider = $this->createMock(Oauth2ScopeProviderInterface::class);
    $provider->method('loadByGrantType')->with('authorization_code')->willReturn($authorization_code_scopes);
    $by_name = [];
    foreach ($authorization_code_scopes as $scope) {
      $by_name[$scope->getName()] = $scope;
    }
    $provider->method('loadByName')->willReturnCallback(fn($name) => $by_name[$name] ?? NULL);

    $user = $this->createMock(UserInterface::class);
    $user->method('getRoles')->willReturn($roles);
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('load')->willReturnCallback(fn($id) => $id === '5' ? $user : NULL);
    $entity_type_manager = $this->createMock(EntityTypeManagerInterface::class);
    $entity_type_manager->method('getStorage')->with('user')->willReturn($storage);

    return new UserGrantScopeRepository($inner, $provider, $entity_type_manager);
  }

  /**
   * Builds a role scope (oauth2_scope) enabled for authorization_code.
   */
  private function drupalScope(string $name, string $role, bool $umbrella = FALSE): Oauth2Scope {
    $scope = $this->createMock(Oauth2Scope::class);
    $scope->method('getName')->willReturn($name);
    $scope->method('isUmbrella')->willReturn($umbrella);
    $scope->method('isGrantTypeEnabled')->willReturn(TRUE);
    $scope->method('get')->willReturnMap([
      ['granularity_id', Oauth2ScopeInterface::GRANULARITY_ROLE],
      ['granularity_configuration', [Oauth2ScopeInterface::GRANULARITY_ROLE => $role]],
    ]);
    $scope->method('getCacheContexts')->willReturn([]);
    $scope->method('getCacheTags')->willReturn([]);
    $scope->method('getCacheMaxAge')->willReturn(-1);
    return $scope;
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
