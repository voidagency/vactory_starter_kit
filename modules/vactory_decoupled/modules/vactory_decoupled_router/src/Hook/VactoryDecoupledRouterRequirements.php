<?php

namespace Drupal\vactory_decoupled_router\Hook;

use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\Router;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_decoupled_router\RouteInterface;

/**
 * Requirements of vactory_decoupled_router, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_decoupled_router_requirements() (Redmine #73607).
 */
class VactoryDecoupledRouterRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return $this->systemRoutes(RequirementSeverity::Warning);
  }

  /**
   * The line of the active system routes without a page.
   *
   * @param \Drupal\Core\Extension\Requirement\RequirementSeverity|int $severity
   *   The severity of the line, given by the caller: the enumeration does not
   *   exist before Drupal 11.2, where reading it would break the whole status
   *   report.
   *
   * @return array
   *   The line, or an empty array when every active route has a page.
   */
  public function systemRoutes(RequirementSeverity|int $severity): array {
    $broken = [];
    $storage = $this->entityTypeManager->getStorage('vactory_route');
    foreach ($storage->loadMultiple() as $route) {
      // A disabled system route serves no page: the router ignores it, so a
      // missing target is not a problem.
      if (!$route instanceof RouteInterface || !$route->status()) {
        continue;
      }
      $problem = $this->targetProblem($route);
      if ($problem !== NULL) {
        $broken[] = $this->t('@route (@path): @problem', [
          '@route' => $route->id(),
          '@path' => $route->getPath(),
          '@problem' => $problem,
        ]);
      }
    }
    if (!$broken) {
      return [];
    }
    return [
      'vactory_decoupled_router_system_routes' => [
        'title' => $this->t('Router: system routes'),
        'value' => $this->formatPlural(count($broken), '1 route without a page', '@count routes without a page'),
        'description' => $this->t('The target of these active system routes does not exist or is not published: the router answers "No route found" for them and the front has no page. Create or publish the target, or disable the route.') . ' ' . implode(' ', array_map('strval', $broken)),
        'severity' => $severity,
      ],
    ];
  }

  /**
   * The router matcher, read from the container.
   *
   * Read from the container, not injected: the hook classes are autowired,
   * and the matcher is not registered by its class in the containers built
   * without the full routing stack (Kernel tests).
   */
  protected function getRouter(): Router {
    return \Drupal::service('router.no_access_checks');
  }

  /**
   * The problem of a system route target, or NULL when it is served.
   *
   * The path is resolved as the router does: when it matches no route the
   * target does not exist; when it matches an entity that is not published,
   * the router serves the error page instead.
   *
   * @param \Drupal\vactory_decoupled_router\RouteInterface $route
   *   The active system route.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup|null
   *   The problem, or NULL when the route has a published target.
   */
  protected function targetProblem(RouteInterface $route): ?TranslatableMarkup {
    try {
      $match = $this->getRouter()->match($route->getPath());
    }
    catch (\Exception $exception) {
      return $this->t('the page does not exist');
    }
    $entity = $this->entityOf($match);
    if ($entity === NULL || $this->isPublished($entity)) {
      return NULL;
    }
    return $this->t('the page is not published');
  }

  /**
   * The entity carried by a route match, whatever its status.
   *
   * @param array $match
   *   The router match information.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when the match carries none.
   */
  protected function entityOf(array $match): ?EntityInterface {
    foreach ($match as $value) {
      if ($value instanceof EntityInterface) {
        return $value;
      }
    }
    return NULL;
  }

  /**
   * Whether the entity of a route is published.
   *
   * A config entity is published when its status is enabled; a content
   * entity that can be unpublished reports it; any other entity type has no
   * unpublished entity.
   */
  protected function isPublished(EntityInterface $entity): bool {
    if ($entity instanceof ConfigEntityInterface) {
      return $entity->status();
    }
    if ($entity instanceof EntityPublishedInterface) {
      return $entity->isPublished();
    }
    return TRUE;
  }

}
