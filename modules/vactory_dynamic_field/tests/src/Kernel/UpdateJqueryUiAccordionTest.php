<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Extension\Dependency;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;

/**
 * Update 9502 enables jquery_ui_accordion on existing sites (Redmine #72497).
 *
 * The site is set up as before the fix: vactory_dynamic_field installed at
 * schema 9501, without jquery_ui_accordion. The update runs with the real
 * module installer, as "drush updb" does.
 *
 * @group vactory_dynamic_field
 */
class UpdateJqueryUiAccordionTest extends KernelTestBase {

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
    $this->installAsBeforeUpdate9502();
    require_once $this->root . '/core/includes/update.inc';
    require_once dirname(__DIR__, 3) . '/vactory_dynamic_field.install';
  }

  /**
   * The update installs jquery_ui_accordion and its library is then served.
   */
  public function testInstallsAccordion(): void {
    $pending = update_get_update_list()['vactory_dynamic_field']['pending'] ?? [];
    $this->assertArrayHasKey(9502, $pending, 'Update 9502 is pending, as drush updb sees it.');

    vactory_dynamic_field_update_9502();
    $this->container = \Drupal::getContainer();

    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('jquery_ui_accordion'), 'jquery_ui_accordion is installed.');
    $this->assertTrue($handler->moduleExists('jquery_ui'), 'jquery_ui, its dependency, is installed.');
    $accordion = $this->container->get('library.discovery')
      ->getLibraryByName('jquery_ui_accordion', 'accordion');
    $this->assertNotEmpty($accordion, 'The library jquery_ui_accordion/accordion is known.');
    $libraries = $this->container->get('library.dependency_resolver')
      ->getLibrariesWithDependencies(['vactory_dynamic_field/dynamic.modal']);
    $this->assertContains('jquery_ui_accordion/accordion', $libraries);
  }

  /**
   * Running the update again changes nothing.
   */
  public function testIdempotent(): void {
    vactory_dynamic_field_update_9502();
    $this->container = \Drupal::getContainer();
    $this->assertNull(vactory_dynamic_field_update_9502());
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('jquery_ui_accordion'));
  }

  /**
   * Installs vactory_dynamic_field at schema 9501, without the accordion.
   *
   * The dependencies declared before the fix are installed with the real
   * installer, then the module itself without dependency resolution, as on a
   * site installed before jquery_ui_accordion was declared.
   */
  protected function installAsBeforeUpdate9502(): void {
    $info = $this->container->get('extension.list.module')->get('vactory_dynamic_field')->info;
    $dependencies = [];
    foreach ($info['dependencies'] as $dependency) {
      $dependencies[] = Dependency::createFromString($dependency)->getName();
    }
    $before = array_values(array_diff($dependencies, ['jquery_ui_accordion']));
    $this->installWithDependencies($before);
    $this->container->get('module_installer')->install(['vactory_dynamic_field'], FALSE);
    $this->container = \Drupal::getContainer();
    $this->container->get('update.update_hook_registry')->setInstalledVersion('vactory_dynamic_field', 9501);

    $handler = $this->container->get('module_handler');
    $this->assertTrue($handler->moduleExists('vactory_dynamic_field'), 'vactory_dynamic_field is installed.');
    $this->assertFalse($handler->moduleExists('jquery_ui_accordion'), 'jquery_ui_accordion is not installed before the update.');
  }

}
