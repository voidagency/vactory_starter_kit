<?php

namespace Drupal\vactory_notifications\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\vactory_notifications\Drush\Commands\NotificationsDrushCommands as DrushNotificationsDrushCommands;

/**
 * Former location of the clear-expired-notifications command.
 *
 * Kept until 3.5 for code that builds this class; the command itself is
 * declared in the class of the same name under Drush\Commands.
 *
 * Deprecated in vactory_starter_kit 3.4.2, removed in 3.5.0: run
 * "drush clear-expired-notifications" instead.
 */
class NotificationsDrushCommands extends DrushNotificationsDrushCommands {

  /**
   * Builds the command, with the same arguments as before 3.4.2.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerChannelFactory,
  ) {
    // The profile version scheme does not follow drupal.org's: the sniff on
    // the message layout does not apply.
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError
    @trigger_error('Drupal\\vactory_notifications\\Commands\\NotificationsDrushCommands is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use Drupal\\vactory_notifications\\Drush\\Commands\\NotificationsDrushCommands instead. See https://github.com/voidagency/vactory_starter_kit/pull/1253', E_USER_DEPRECATED);
    parent::__construct($entityTypeManager, $loggerChannelFactory, \Drupal::configFactory());
  }

}
