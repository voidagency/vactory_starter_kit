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
   * Off: the field shipped by the module fails the schema.
   *
   * The field config
   * field.field.block_content.vactory_block_component.field_dynamic_block_components
   * has no schema for default_value.0.value and settings.allowed_providers
   * (field type field_wysiwyg_dynamic). Known keys, listed with their ticket
   * in vactory_core/tests/fixtures/shipped-config-missing-schema.txt
   * (Redmine #71770). Turn strict back on once they have a schema.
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
