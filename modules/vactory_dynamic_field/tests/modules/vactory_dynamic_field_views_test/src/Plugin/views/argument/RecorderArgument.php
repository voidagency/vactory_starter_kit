<?php

namespace Drupal\vactory_dynamic_field_views_test\Plugin\views\argument;

use Drupal\views\Attribute\ViewsArgument;
use Drupal\views\Plugin\views\argument\ArgumentPluginBase;

/**
 * Records the raw argument a view receives, for the tests.
 *
 * The argument is kept as it is given to the view, without filtering: the
 * tests of vactory_dynamic_field read the argument a view is given.
 *
 * @ingroup views_argument_handlers
 */
#[ViewsArgument(id: 'vdf_recorder')]
class RecorderArgument extends ArgumentPluginBase {

  /**
   * The raw arguments received, in order.
   *
   * @var string[]
   */
  public static array $received = [];

  /**
   * {@inheritdoc}
   */
  public function setArgument($arg) {
    $this->argument = $arg;
    self::$received[] = $arg;
    return TRUE;
  }

  /**
   * {@inheritdoc}
   */
  public function query($group_by = FALSE) {
    // The recorder does not filter the view.
  }

}
