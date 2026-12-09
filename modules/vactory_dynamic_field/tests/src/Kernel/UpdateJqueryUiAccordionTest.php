<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\KernelTests\KernelTestBase;

/**
 * Update 9502 enables jquery_ui_accordion when missing (Redmine #72497).
 *
 * @group vactory_dynamic_field
 */
class UpdateJqueryUiAccordionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Module installer mock.
   *
   * @var \PHPUnit\Framework\MockObject\MockObject
   */
  protected $installer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/vactory_dynamic_field.install';
    $this->installer = $this->createMock(ModuleInstallerInterface::class);
    $this->container->set('module_installer', $this->installer);
  }

  /**
   * The module is enabled when it is not installed.
   */
  public function testInstallsMissingModule(): void {
    $this->installer->expects($this->once())->method('install')->with(['jquery_ui_accordion']);
    $this->assertTrue(function_exists('vactory_dynamic_field_update_9502'), 'Update hook 9502 exists.');
    vactory_dynamic_field_update_9502();
  }

  /**
   * Nothing is installed when the module is already enabled.
   */
  public function testWhenAlreadyEnabled(): void {
    $this->enableModules(['jquery_ui', 'jquery_ui_accordion']);
    $this->installer->expects($this->never())->method('install');
    $this->assertNull(vactory_dynamic_field_update_9502());
  }

}
