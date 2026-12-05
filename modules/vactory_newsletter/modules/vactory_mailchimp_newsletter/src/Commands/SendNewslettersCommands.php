<?php

namespace Drupal\vactory_mailchimp_newsletter\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\vactory_mailchimp_newsletter\Drush\Commands\SendNewslettersCommands as DrushSendNewslettersCommands;
use Drupal\vactory_mailchimp_newsletter\Services\CampaignsService;

/**
 * Former location of the send_newsletters command.
 *
 * Kept until 3.5 for code that calls the newsletters_send.commands service
 * or this class; the command itself is declared in
 * \Drupal\vactory_mailchimp_newsletter\Drush\Commands\SendNewslettersCommands.
 *
 * Deprecated in vactory_starter_kit 3.4.0, removed in 3.5.0: run
 * "drush send_newsletters" instead.
 */
class SendNewslettersCommands extends DrushSendNewslettersCommands {

  /**
   * Builds the command; without arguments, as before 3.4.0.
   */
  public function __construct(
    ?CampaignsService $campaigns = NULL,
    ?EntityTypeManagerInterface $entityTypeManager = NULL,
    ?LoggerChannelFactoryInterface $loggerChannelFactory = NULL,
  ) {
    if ($campaigns === NULL) {
      // The profile version scheme does not follow drupal.org's: the sniff on
      // the message layout does not apply.
      // phpcs:ignore Drupal.Semantics.FunctionTriggerError
      @trigger_error('Drupal\\vactory_mailchimp_newsletter\\Commands\\SendNewslettersCommands is deprecated in vactory_starter_kit:3.4.0 and is removed from vactory_starter_kit:3.5.0. Run "drush send_newsletters" instead. See https://github.com/voidagency/vactory_starter_kit/pull/1024', E_USER_DEPRECATED);
    }
    parent::__construct(
      $campaigns ?? \Drupal::service('vactory_mailchimp_newsletter.campaigns.manage'),
      $entityTypeManager ?? \Drupal::entityTypeManager(),
      $loggerChannelFactory ?? \Drupal::service('logger.factory'),
    );
  }

}
