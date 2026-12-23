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
