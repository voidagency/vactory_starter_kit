<?php

namespace Drupal\vactory_content_access\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteMatch;
use Drupal\node\NodeInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the 404 of a restricted node page when the type is set to 404.
 *
 * The node access hook denies a restricted node before the theme renders it:
 * the node page would answer 403. The "Redirect to" setting of the type said
 * 404 (the default): the page keeps answering 404, as before (Redmine #71355).
 */
class NodePageNotFoundSubscriber implements EventSubscriberInterface {

  /**
   * Builds the subscriber.
   */
  public function __construct(protected ConfigFactoryInterface $configFactory) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // Before the exception loggers and the HTML error pages.
    return [KernelEvents::EXCEPTION => ['onException', 100]];
  }

  /**
   * Turns the 403 of a restricted node page into a 404 when set so.
   */
  public function onException(ExceptionEvent $event): void {
    if (!$event->getThrowable() instanceof AccessDeniedHttpException) {
      return;
    }
    $route_match = RouteMatch::createFromRequest($event->getRequest());
    $node = $route_match->getParameter('node');
    if ($route_match->getRouteName() !== 'entity.node.canonical' || !$node instanceof NodeInterface || !$node->isPublished()) {
      return;
    }
    $config = $this->configFactory->get('vactory_content_access.settings');
    $bundle = $node->bundle();
    if ((int) $config->get($bundle . '_content_type') !== 1 || $config->get($bundle . '_redirect_to') == 403) {
      return;
    }
    $denied = $node->access('view', NULL, TRUE);
    if ($denied->isForbidden() && str_contains((string) $denied->getReason(), 'vactory_content_access')) {
      $event->setThrowable(new NotFoundHttpException());
    }
  }

}
