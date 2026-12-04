<?php

/**
 * @file
 * Stand-in for the Drush batch runner, absent from a Kernel test.
 *
 * The generator calls drush_backend_batch_process() when it runs from the
 * command line; the test runs the queued batch operations itself.
 */

namespace Drupal\vactory_image_sitemap\Services;

/**
 * Does nothing: the test runs the batch operations.
 */
function drush_backend_batch_process() {
}
