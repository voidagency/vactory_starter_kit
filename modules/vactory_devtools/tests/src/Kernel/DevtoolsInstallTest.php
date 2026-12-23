<?php

namespace Drupal\Tests\vactory_devtools\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\KernelTests\KernelTestBase;
use Symfony\Component\Yaml\Yaml;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Installing vactory_devtools skips the modules absent from the code base.
 *
 * Its hook_install() installs the development modules listed under "install"
 * in its .info.yml. Some of them are not required by the profile (webprofiler,
 * modules_weight, module_filter), and devel, twig_vardumper and styleguide are
 * only in the require-dev of the profile, never installed in a project that
 * requires the profile (Redmine #72706). The installation failed on the first
 * absent module; it now installs those present and reports the others.
 *
 * @group vactory_devtools
 */
#[RunTestsInSeparateProcesses]
class DevtoolsInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules of the profile stay discovered once other modules are
    // installed only when the profile is the install profile, as on the sites.
    $this->setInstallProfile('vactory_starter_kit');
    // The user module clears its data of the uninstalled modules.
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
  }

  /**
   * {@inheritdoc}
   *
   * Uses the route provider of a site instead of the on-demand one of kernel
   * tests: the route subscriber of devel reads routes while the router is
   * rebuilt, which the on-demand provider reports as a recursive rebuild.
   */
  public function register(ContainerBuilder $container): void {
    parent::register($container);
    $id = 'router.route_provider';
    while ($container->hasAlias($id)) {
      $id = (string) $container->getAlias($id);
    }
    $container->setDefinition($id, $container->getDefinition('test.router.route_provider'));
  }

  /**
   * Installs the module through the module installer, as drush en does.
   */
  public function testInstallSkipsAbsentModules(): void {
    $listed = $this->listedModules();
    $available = $this->container->get('extension.list.module')->getList();
    $absent = array_values(array_diff($listed, array_keys($available)));
    $present = array_values(array_intersect($listed, array_keys($available)));

    $this->container->get('router.builder')->rebuild();
    $this->container->get('module_installer')->install(['vactory_devtools']);

    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('vactory_devtools'));
    foreach ($present as $module) {
      $this->assertTrue($module_handler->moduleExists($module), "$module is installed.");
    }
    foreach ($absent as $module) {
      $this->assertFalse($module_handler->moduleExists($module), "$module is not installed.");
    }

    $warnings = array_map('strval', $this->container->get('messenger')
      ->messagesByType(MessengerInterface::TYPE_WARNING));
    if ($absent) {
      $this->assertCount(1, $warnings);
      foreach ($absent as $module) {
        $this->assertStringContainsString($module, $warnings[0]);
      }
    }
    else {
      $this->assertSame([], $warnings);
    }

    if ($module_handler->moduleExists('devel')) {
      $this->assertSame('var_dumper', $this->config('devel.settings')->get('devel_dumper'));
    }
  }

  /**
   * Uninstalling removes the modules it installed, not those already there.
   *
   * The site had views_ui and field_ui before vactory_devtools; the
   * uninstallation removed them with their dependents when all the listed
   * modules were present, and removed nothing when one was absent
   * (Redmine #72862).
   */
  public function testUninstallRemovesOnlyWhatItInstalled(): void {
    $listed = $this->listedModules();
    $available = $this->container->get('extension.list.module')->getList();
    $installed_here = array_values(array_diff(array_intersect($listed, array_keys($available)), ['views_ui', 'field_ui']));
    $installer = $this->container->get('module_installer');
    $this->container->get('router.builder')->rebuild();
    $installer->install(['views_ui', 'field_ui']);
    $this->assertNotEmpty($installed_here);

    $installer->install(['vactory_devtools']);
    $installer->uninstall(['vactory_devtools']);

    // The installed modules as the next request reads them: the module list
    // of the current container is rebuilt by the outer uninstallation, from
    // the list it read before the hook.
    $installed = $this->container->get('config.factory')->get('core.extension')->get('module');
    $this->assertArrayHasKey('views_ui', $installed);
    $this->assertArrayHasKey('field_ui', $installed);
    $this->assertArrayNotHasKey('vactory_devtools', $installed);
    foreach ($installed_here as $module) {
      $this->assertArrayNotHasKey($module, $installed, "$module is uninstalled.");
    }
    $this->assertNull($this->container->get('state')->get('vactory_devtools.installed_modules'));
  }

  /**
   * A module that a module of the site needs is kept, the others go.
   *
   * The test module needs devel: devel stays, with a warning.
   */
  public function testUninstallKeepsModulesTheSiteNeeds(): void {
    $available = $this->container->get('extension.list.module')->getList();
    if (!isset($available['devel'])) {
      $this->markTestSkipped('devel is not in the code base.');
    }
    $installer = $this->container->get('module_installer');
    $this->container->get('router.builder')->rebuild();
    $installer->install(['vactory_devtools']);
    $installer->install(['vactory_devtools_test']);
    $this->container->get('messenger')->deleteAll();

    $installer->uninstall(['vactory_devtools']);

    $installed = $this->container->get('config.factory')->get('core.extension')->get('module');
    $this->assertArrayNotHasKey('vactory_devtools', $installed);
    $this->assertArrayHasKey('devel', $installed);
    if (isset($available['stage_file_proxy'])) {
      $this->assertArrayNotHasKey('stage_file_proxy', $installed);
    }
    $warnings = array_map('strval', $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_WARNING));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString('devel (vactory_devtools_test)', $warnings[0]);
  }

  /**
   * Installed before the change, nothing is uninstalled: listed, reported.
   */
  public function testUninstallWithoutRecordKeepsModules(): void {
    $listed = $this->listedModules();
    $installer = $this->container->get('module_installer');
    $this->container->get('router.builder')->rebuild();
    $installer->install(['vactory_devtools']);
    $this->container->get('state')->delete('vactory_devtools.installed_modules');
    $this->container->get('messenger')->deleteAll();
    $installed = array_values(array_filter($listed, [$this->container->get('module_handler'), 'moduleExists']));
    $this->assertNotEmpty($installed);

    $installer->uninstall(['vactory_devtools']);

    $still_installed = $this->container->get('config.factory')->get('core.extension')->get('module');
    foreach ($installed as $module) {
      $this->assertArrayHasKey($module, $still_installed, "$module is kept.");
    }
    $warnings = array_map('strval', $this->container->get('messenger')->messagesByType(MessengerInterface::TYPE_WARNING));
    $this->assertCount(1, $warnings);
    $this->assertStringContainsString($installed[0], $warnings[0]);
  }

  /**
   * Returns the modules listed under "install" in vactory_devtools.info.yml.
   *
   * @return string[]
   *   Machine names of modules.
   */
  protected function listedModules(): array {
    $path = $this->container->get('extension.list.module')->getPath('vactory_devtools');
    $info = Yaml::parseFile($this->root . '/' . $path . '/vactory_devtools.info.yml');
    $this->assertNotEmpty($info['install']);
    return $info['install'];
  }

}
