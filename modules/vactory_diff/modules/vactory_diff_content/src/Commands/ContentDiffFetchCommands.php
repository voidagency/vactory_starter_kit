<?php

namespace Drupal\vactory_diff_content\Commands;

use Drupal\vactory_diff_content\Drush\Commands\ContentDiffFetchCommands as DrushContentDiffFetchCommands;
use Drupal\vactory_diff_content\Service\ContentDiffService;

/**
 * Former location of the vactory_diff_content_fetch command.
 *
 * Kept until 3.5 for code that builds this class; the command itself is
 * declared in the class of the same name under Drush\Commands.
 *
 * Deprecated in vactory_starter_kit 3.4.2, removed in 3.5.0: run
 * "drush vactory_diff_content_fetch" instead.
 */
class ContentDiffFetchCommands extends DrushContentDiffFetchCommands {

  /**
   * Builds the command, with the same arguments as before 3.4.2.
   */
  public function __construct(ContentDiffService $diffService) {
    // The profile version scheme does not follow drupal.org's: the sniff on
    // the message layout does not apply.
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError
    @trigger_error('Drupal\\vactory_diff_content\\Commands\\ContentDiffFetchCommands is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use Drupal\\vactory_diff_content\\Drush\\Commands\\ContentDiffFetchCommands instead. See https://github.com/voidagency/vactory_starter_kit/pull/PRNUM', E_USER_DEPRECATED);
    parent::__construct($diffService);
  }

}
