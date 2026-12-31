<?php

namespace Drupal\vactory_decoupled\Controller;

use Symfony\Component\HttpFoundation\Request;

// phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
/**
 * Signals a call to a route of the "Edit live" mode.
 *
 * The Next front no longer calls these routes since @vactorynext/core 3.4.0.
 * Each call raises a deprecation and writes a warning in the
 * vactory_decoupled log, so that the sites can see the calls that are left.
 *
 * @deprecated in vactory_starter_kit:3.4.2 and is removed from
 *   vactory_starter_kit:3.4.3. The "Edit live" mode is removed, with its
 *   routes.
 * @see https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md
 */
// phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
trait LiveModeRouteDeprecationTrait {

  /**
   * Raises the deprecation of a route of the "Edit live" mode, and logs it.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request of the route.
   */
  protected function deprecatedLiveModeRoute(Request $request): void {
    $route = $request->attributes->get('_route') ?? $request->getPathInfo();
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat
    @trigger_error(sprintf('The "%s" route of the "Edit live" mode is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.4.3. Remove the "Edit live" mode from the front (@vactorynext/core 3.4.0). See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md', $route), E_USER_DEPRECATED);
    $this->getLogger('vactory_decoupled')->warning('Deprecated "Edit live" mode route called: %route (%path). It is removed in vactory_starter_kit 3.4.3: remove the "Edit live" mode from the Next front.', [
      '%route' => $route,
      '%path' => $request->getPathInfo(),
    ]);
  }

}
