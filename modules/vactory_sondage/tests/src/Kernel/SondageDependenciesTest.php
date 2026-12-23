<?php

namespace Drupal\Tests\vactory_sondage\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_sondage\Services\SondageManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Vactory_sondage has the modules its services need declared.
 *
 * Its manager takes vacory_decoupled.media_file_manager, a service of
 * vactory_decoupled: without vactory_decoupled declared, "drush en" left a
 * container that does not compile (ServiceNotFoundException, Redmine #72223).
 *
 * @group vactory_sondage
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class SondageDependenciesTest extends KernelTestBase {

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
   * The container compiles with the module and its declared dependencies.
   *
   * Only the container is checked: with their config, some modules the
   * module depends on do not install alone yet (see Redmine #72223).
   */
  public function testServicesWithDeclaredDependencies(): void {
    $this->enableWithDeclaredDependencies('vactory_sondage');

    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('vactory_sondage'));
    $this->assertTrue($module_handler->moduleExists('vactory_decoupled'));
    $this->assertInstanceOf(
      SondageManager::class,
      $this->container->get('vactory_sondage.manager')
    );
  }

}
