<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;

/**
 * The libraries of vactory_dynamic_field depend on libraries that exist.
 *
 * A dependency on a missing library is dropped without a word: the widgets
 * modal depended on core/jquery.ui.accordion, removed from Drupal core, and
 * failed with "accordion is not a function" (Redmine #72497).
 *
 * @group vactory_dynamic_field
 * @group dependencies
 */
class LibraryDependenciesTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: this test checks libraries, not config schemas.
   *
   * With the profile as install profile, its config/install overrides the
   * config of the modules, and system.cron of the profile already fails the
   * schema (see DynamicFieldInstallTest).
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // As "drush en vactory_dynamic_field": declared dependencies only.
    $this->installWithDependencies(['vactory_dynamic_field']);
  }

  /**
   * Every dependency of every library of the module is a known library.
   */
  public function testDependenciesExist(): void {
    $discovery = $this->container->get('library.discovery');
    $missing = [];
    foreach ($discovery->getLibrariesByExtension('vactory_dynamic_field') as $name => $library) {
      foreach ($library['dependencies'] ?? [] as $dependency) {
        [$extension, $dependency_name] = explode('/', $dependency, 2);
        if (!$discovery->getLibraryByName($extension, $dependency_name)) {
          $missing[] = "vactory_dynamic_field/$name: $dependency";
        }
      }
    }
    $this->assertSame([], $missing);
  }

  /**
   * The widgets modal loads the jQuery UI accordion it calls.
   */
  public function testModalLoadsAccordion(): void {
    $resolver = $this->container->get('library.dependency_resolver');
    $libraries = $resolver->getLibrariesWithDependencies(['vactory_dynamic_field/dynamic.modal']);
    $this->assertContains('jquery_ui_accordion/accordion', $libraries);

    $accordion = $this->container->get('library.discovery')
      ->getLibraryByName('jquery_ui_accordion', 'accordion');
    $files = array_column($accordion['js'], 'data');
    $this->assertNotEmpty(preg_grep('@/widgets/accordion(-min)?\.js$@', $files), 'The accordion widget script is in the library.');
  }

}
