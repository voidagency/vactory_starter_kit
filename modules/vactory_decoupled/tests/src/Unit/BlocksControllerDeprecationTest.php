<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_decoupled\Controller\BlocksController;

/**
 * BlocksController, without route, signals its use (Redmine #72859).
 *
 * @group vactory_decoupled
 * @group legacy
 */
class BlocksControllerDeprecationTest extends UnitTestCase {

  /**
   * Building the controller triggers the deprecation.
   */
  public function testDeprecated(): void {
    $this->expectDeprecation('Drupal\vactory_decoupled\Controller\BlocksController is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. It has no route: the front reads the blocks of a page in the "internal_blocks" attribute of the node. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md');
    new BlocksController($this->createMock(BlockManagerInterface::class), $this->createMock(ThemeManagerInterface::class));
  }

}
