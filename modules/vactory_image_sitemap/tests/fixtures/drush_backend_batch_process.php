<?php

/**
 * @file
 * Test double for Drush's batch runner, used by the Kernel tests.
 */

namespace Drupal\vactory_image_sitemap\Services;

/**
 * Stands in for Drush's batch runner in tests.
 *
 * ImageSitemapGenerator::process() calls drush_backend_batch_process() when
 * PHP runs from the command line, as PHPUnit does. Drush is not loaded in a
 * kernel test: this function, in the namespace of the service, is found
 * first. The batch stays queued, so the test can read it with batch_get().
 */
function drush_backend_batch_process() {
}
