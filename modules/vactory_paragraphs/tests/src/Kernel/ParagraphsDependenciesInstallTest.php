<?php

namespace Drupal\Tests\vactory_paragraphs\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The vactory_paragraphs module installs with the modules it declares.
 *
 * Its config (form and view displays of the "views_reference" paragraph)
 * needs viewsreference, which the module did not declare: installed with its
 * dependencies only, the install failed with UnmetDependenciesException. A
 * site install hid it (the profile installs viewsreference), as did tests
 * listing viewsreference first; a change in the order of a grouped install
 * (Drupal 11.1+) brought it back in the CI of Redmine #72292.
 *
 * @group vactory_paragraphs
 */
#[RunTestsInSeparateProcesses]
class ParagraphsDependenciesInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   *
   * Shipped config whose keys have no schema, listed in
   * vactory_core/tests/fixtures/shipped-config-missing-schema.txt (Redmine
   * #71770): not the subject of this test.
   */
  protected static $configSchemaCheckerExclusions = [
    'core.entity_form_display.paragraph.vactory_component.default',
    'core.entity_form_display.paragraph.vactory_paragraph_block.default',
    'core.entity_form_display.paragraph.vactory_paragraph_multi_template.default',
    'core.entity_form_display.paragraph.views_reference.default',
    'field.field.block_content.vactory_block_component.field_dynamic_block_components',
    'field.field.paragraph.vactory_component.field_vactory_component',
    'field.field.paragraph.vactory_paragraph_tab.field_tab_templates',
    'vactory_dynamic_field.settings',
    'metatag.metatag_defaults.node',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
  }

  /**
   * Installing the module alone installs every module its config needs.
   */
  public function testInstallWithDeclaredDependencies(): void {
    $this->container->get('module_installer')->install(['vactory_paragraphs']);

    $this->assertTrue($this->container->get('module_handler')->moduleExists('viewsreference'));
    $this->assertNotNull($this->container->get('config.storage')->read('core.entity_form_display.paragraph.views_reference.default'));
  }

}
