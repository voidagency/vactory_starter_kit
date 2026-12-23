<?php

namespace Drupal\Tests\vactory_content_inline_edit\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_content_inline_edit\Controller\VactoryContentInlineEditController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Vactory_content_inline_edit installs with its declared dependencies only.
 *
 * Its controller uses paragraphs, node and the widgets manager of
 * vactory_dynamic_field: without them declared, "drush en" accepted the
 * module and its pages failed at runtime (Redmine #72262).
 *
 * @group vactory_content_inline_edit
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class InlineEditInstallTest extends KernelTestBase {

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
   * Installing the module alone brings what its code needs.
   */
  public function testInstallWithDeclaredDependencies(): void {
    $this->installWithDependencies(['vactory_content_inline_edit']);

    $module_handler = $this->container->get('module_handler');
    $modules = [
      'vactory_content_inline_edit',
      'node',
      'paragraphs',
      'vactory_dynamic_field',
    ];
    foreach ($modules as $module) {
      $this->assertTrue($module_handler->moduleExists($module), "$module is installed.");
    }
    // The controller of the inline edit pages is built from the container.
    $controller = $this->container->get('class_resolver')
      ->getInstanceFromDefinition(VactoryContentInlineEditController::class);
    $this->assertInstanceOf(VactoryContentInlineEditController::class, $controller);
  }

}
