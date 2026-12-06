<?php

namespace Drupal\Tests\vactory_decoupled\Unit\OAuth2;

use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\OAuth2\UserGrantScopeRepository;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;

/**
 * Default scopes of the user tokens (Redmine #72212).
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
