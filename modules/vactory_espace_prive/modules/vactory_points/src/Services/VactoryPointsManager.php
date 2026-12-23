<?php

namespace Drupal\vactory_points\Services;

use Drupal\Core\Entity\EntityInterface;
use Drupal\user\UserInterface;
use Drupal\vactory_points\Event\VactoryPointsEditEvent;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Vactory Points Manager service.
 */
class VactoryPointsManager implements VactoryPointsManagerInterface {

  /**
   * Event dispatcher service.
   *
   * @var \Symfony\Contracts\EventDispatcher\EventDispatcherInterface
   */
  protected $eventDispatcher;

  /**
   * Vactory points manager service constructor.
   *
   * @param \Symfony\Contracts\EventDispatcher\EventDispatcherInterface $eventDispatcher
   *   Event dispatcher service.
   */
  public function __construct(EventDispatcherInterface $eventDispatcher) {
    $this->eventDispatcher = $eventDispatcher;
  }

  /**
   * {@inheritDoc}
   */
  public function triggerUserPointsUpdate(string $action, ?EntityInterface $entity = NULL, ?UserInterface $user = NULL) {
    $event = new VactoryPointsEditEvent($action, $entity, $user);
    $this->eventDispatcher->dispatch($event, VactoryPointsEditEvent::EVENT_NAME);
  }

}
