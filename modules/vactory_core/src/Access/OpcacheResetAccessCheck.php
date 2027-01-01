<?php

namespace Drupal\vactory_core\Access;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\vactory_core\Services\OpcacheResetTokens;

/**
 * Access to the OPcache reset route: a pending token, used once.
 *
 * The token is deleted by this check, whatever its result. Requirement
 * "_vactory_core_opcache_reset_token" of the route (Redmine #73647).
 */
class OpcacheResetAccessCheck implements AccessInterface {

  /**
   * Constructs an OpcacheResetAccessCheck object.
   */
  public function __construct(
    private readonly OpcacheResetTokens $tokens,
  ) {}

  /**
   * Allows the request if its token is pending, and deletes the token.
   */
  public function access(RouteMatchInterface $route_match): AccessResultInterface {
    $token = (string) $route_match->getRawParameter('token');
    return AccessResult::allowedIf($token !== '' && $this->tokens->consume($token))
      ->setCacheMaxAge(0);
  }

}
