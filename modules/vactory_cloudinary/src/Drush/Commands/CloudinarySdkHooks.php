<?php

namespace Drupal\vactory_cloudinary\Drush\Commands;

use Consolidation\AnnotatedCommand\CommandData;
use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;

/**
 * Configures the Cloudinary SDK before each Drush command.
 *
 * The cloudinary_sdk module configures the SDK on each web request
 * (KernelEvents::REQUEST, InitSubscriber), an event Drush never dispatches.
 * Without this hook, a Drush command that loads or saves a cloudinary:// file
 * (drush updb, cron, scripts) fails with "Invalid configuration".
 *
 * A Drush hook, not a subscriber to ConsoleEvents::COMMAND: Drush 13
 * dispatches that event on its own dispatcher, and adds the listeners of
 * modules during that very dispatch, after Drupal bootstrap, too late for it.
 */
class CloudinarySdkHooks extends DrushCommands {

  /**
   * Configures the SDK with the settings of cloudinary_sdk.
   *
   * Same settings as cloudinary_sdk_init() on a web request. They are passed
   * explicitly so that the SDK is configured even if its configuration
   * singleton was created, empty, before the command. Without effect when
   * Cloudinary is not configured (no cloud name).
   */
  #[CLI\Hook(type: HookManager::PRE_COMMAND_HOOK, target: '*')]
  public function initSdk(CommandData $commandData): void {
    if (function_exists('cloudinary_sdk_config_load') && ($config = cloudinary_sdk_config_load())) {
      cloudinary_sdk_init($config);
    }
  }

}
