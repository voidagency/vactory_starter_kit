<?php

namespace Drupal\Tests\vactory_single_content_sync_extra\Kernel;

use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The module comes with the dynamic field and the media it exports.
 *
 * Its processor exports and imports the fields of type field_wysiwyg_dynamic
 * of vactory_dynamic_field and the media they reference, but the module
 * declared neither: enabled alone, it did nothing (Redmine #73183).
 *
 * @group vactory_single_content_sync_extra
 */
#[RunTestsInSeparateProcesses]
class DeclaredDependenciesTest extends ModuleInstallTestBase {

  /**
   * As "drush en": the field type and the media come with the module.
   */
  public function testInstallsWithDynamicFieldAndMedia(): void {
    $this->container->get('module_installer')->install(['vactory_single_content_sync_extra']);
    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('vactory_dynamic_field'));
    $this->assertTrue($module_handler->moduleExists('media'));
    $this->assertTrue($this->container->get('plugin.manager.field.field_type')->hasDefinition('field_wysiwyg_dynamic'));
    $this->assertTrue($this->container->get('entity_type.manager')->hasDefinition('media'));
    $processor = $this->container->get('plugin.manager.single_content_sync_field_processor')->createInstance('vactory_component');
    $this->assertSame('field_wysiwyg_dynamic', $processor->getPluginDefinition()['field_type']);
  }

}
