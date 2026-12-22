<?php

namespace Drupal\vactory_dynamic_field_dummy\Commands;

use Drupal\vactory_dynamic_field\WidgetsManager;
use Drupal\vactory_dynamic_field_dummy\Drush\Commands\DynamicFieldDummyCommands as DrushDynamicFieldDummyCommands;

/**
 * Former location of the df-settings-examples-section command.
 *
 * Kept until 3.5 for code that builds this class; the command itself is
 * declared in the class of the same name under Drush\Commands.
 *
 * Deprecated in vactory_starter_kit 3.4.2, removed in 3.5.0: run
 * "drush df-settings-examples-section" instead.
 */
class DynamicFieldDummyCommands extends DrushDynamicFieldDummyCommands {

  /**
   * Builds the command, with the same arguments as before 3.4.2.
   */
  public function __construct(WidgetsManager $vactoryProviderManager) {
    // The profile version scheme does not follow drupal.org's: the sniff on
    // the message layout does not apply.
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError
    @trigger_error('Drupal\\vactory_dynamic_field_dummy\\Commands\\DynamicFieldDummyCommands is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use Drupal\\vactory_dynamic_field_dummy\\Drush\\Commands\\DynamicFieldDummyCommands instead. See https://github.com/voidagency/vactory_starter_kit/pull/PRNUM', E_USER_DEPRECATED);
    parent::__construct($vactoryProviderManager);
  }

}
