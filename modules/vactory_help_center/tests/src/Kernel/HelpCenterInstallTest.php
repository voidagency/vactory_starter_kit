<?php

namespace Drupal\Tests\vactory_help_center\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Vactory_help_center declares the modules its config/install needs.
 *
 * Its config/install needs entity_reference_revisions, the field storage and
 * media.type.image of vactory_field, the paragraph types of
 * vactory_paragraphs and vactory_cross_content: without them declared,
 * "drush en" stopped on unmet config dependencies (Redmine #72338).
 *
 * Only the config is checked: with their config and services, some modules
 * the module depends on do not install alone yet (vactory_paragraphs,
 * vactory_cross_content).
 *
 * @group vactory_help_center
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class HelpCenterInstallTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: this test checks dependencies, not config schemas.
   *
   * With the profile as install profile, its config/install overrides the
   * config of the modules (see DynamicFieldInstallTest).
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
  }

  /**
   * The config/install of the module needs only declared modules.
   *
   * Their config comes with them: field.storage.node.field_vactory_paragraphs
   * and media.type.image from vactory_field, the paragraph types from
   * vactory_paragraphs.
   */
  public function testInstallConfigNeedsDeclaredModules(): void {
    $this->assertSame([], $this->configNeedingUndeclaredModules('vactory_help_center', 'install'));
  }

}
