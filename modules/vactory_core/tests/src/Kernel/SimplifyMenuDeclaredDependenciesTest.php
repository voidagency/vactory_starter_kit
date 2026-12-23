<?php

namespace Drupal\Tests\vactory_core\Kernel;

use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Twig function simplify_menu() runs with vactory_core alone.
 *
 * Vactory_core replaces the menu service of simplify_menu: its tree reads the
 * fields of menu_link_content, and the patch of the profile on simplify_menu
 * filters the links by language with menu_manipulator. A site with
 * vactory_core and without one of the two failed on the first page that
 * renders a menu with simplify_menu() (headers, private space, toolbox,
 * menus endpoint of vactory_decoupled, templates of the projects)
 * (Redmine #71512).
 *
 * @group vactory_core
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class SimplifyMenuDeclaredDependenciesTest extends ModuleInstallTestBase {

  /**
   * The menu renders after the install of vactory_core alone.
   */
  public function testSimplifyMenuRendersWithDeclaredDependencies(): void {
    $this->container->get('module_installer')->install(['vactory_core']);

    $output = (string) $this->container->get('twig')
      ->createTemplate("{{ simplify_menu('main').menu_tree is iterable ? 'rendered' : 'empty' }}")
      ->render([]);

    $this->assertSame('rendered', $output);
  }

}
