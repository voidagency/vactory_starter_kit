<?php

namespace Drupal\vactory_diff_config_client\Commands;

use Drupal\vactory_diff_config_client\Drush\Commands\ConfigCompareCommands as DrushConfigCompareCommands;
use Drupal\vactory_diff_config_client\Service\ConfigComparisonService;

/**
 * Former location of the vactory_diff_config_compare command.
 *
 * Kept until 3.5 for code that builds this class; the command itself is
 * declared in the class of the same name under Drush\Commands.
 *
 * Deprecated in vactory_starter_kit 3.4.2, removed in 3.5.0: run
 * "drush vactory_diff_config_compare" instead.
 */
class ConfigCompareCommands extends DrushConfigCompareCommands {

  /**
   * Builds the command, with the same arguments as before 3.4.2.
   */
  public function __construct(ConfigComparisonService $comparison_service) {
    // The profile version scheme does not follow drupal.org's: the sniff on
    // the message layout does not apply.
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError
    @trigger_error('Drupal\\vactory_diff_config_client\\Commands\\ConfigCompareCommands is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use Drupal\\vactory_diff_config_client\\Drush\\Commands\\ConfigCompareCommands instead. See https://github.com/voidagency/vactory_starter_kit/pull/PRNUM', E_USER_DEPRECATED);
    parent::__construct($comparison_service);
  }

}
