<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Each module of the profile installs alone, with its declared dependencies.
 *
 * Projects enable the modules of the profile one by one ("drush en",
 * Features), on sites whose other modules and config vary. A module that
 * relies on a module it does not declare, or on config shipped by the
 * profile only, installs on a site of the profile and fails elsewhere
 * (UnmetDependenciesException, missing service or entity type, error in
 * hook_install()). ResourceConfigInstallDependencyTest checks the shipped
 * config without installing; this test installs each module, as "drush en"
 * does, on a site with only the required core modules, and catches what
 * the code needs too (Redmine #71392, #73043).
 *
 * @group vactory_core
 * @group dependencies
 */
class ModuleInstallsAloneTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * The required core modules: those of every site.
   */
  protected static $modules = ['system', 'user', 'path_alias'];

  /**
   * {@inheritdoc}
   *
   * The schema of the shipped config is checked by ShippedConfigSchemaTest.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. Not cached here.
    if ($container->hasDefinition('cache.jsonapi_resource_types')) {
      $container->register('cache.jsonapi_resource_types', NullBackend::class)
        ->addArgument('jsonapi_resource_types');
    }
    // The route provider of a site, not the on-demand one of kernel tests:
    // route subscribers that read routes during the rebuild (devel) are
    // reported as a recursive rebuild by the latter.
    $id = 'router.route_provider';
    while ($container->hasAlias($id)) {
      $id = (string) $container->getAlias($id);
    }
    $container->setDefinition($id, $container->getDefinition('test.router.route_provider'));
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules of the profile are only discovered when the profile is the
    // install profile, as on the sites of the projects.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user']);
    $this->installSchema('user', ['users_data']);
    // Anonymous and the first account exist on every site: default_content
    // imports as the latter.
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The module installs with the modules it declares, and they are enabled.
   */
  #[DataProvider('modules')]
  public function testInstallsAlone(string $module, string $info_file): void {
    $this->container->get('module_installer')->install([$module]);

    $module_handler = \Drupal::moduleHandler();
    $this->assertTrue($module_handler->moduleExists($module));
    // A dependency Drupal does not read (a string and not a list) is not
    // enabled with the module.
    $info = Yaml::decode(file_get_contents($info_file)) ?: [];
    $this->assertIsArray($info['dependencies'] ?? [], 'The dependencies of ' . $module . ' are a list.');
    foreach ($info['dependencies'] ?? [] as $dependency) {
      // "project:module (>=1.0)" gives "module".
      $parts = explode(':', $dependency);
      $name = trim(explode(' ', trim(end($parts)))[0]);
      $this->assertTrue($module_handler->moduleExists($name), $name . ', declared by ' . $module . ', is enabled.');
    }
  }

  /**
   * The modules of the profile.
   *
   * @return array<string, string[]>
   *   Module name and path of its .info.yml, keyed by module name.
   */
  public static function modules(): array {
    $profile = dirname(__DIR__, 5);
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($profile . '/modules', \FilesystemIterator::SKIP_DOTS),
      fn(\SplFileInfo $file) => !in_array($file->getFilename(), ['tests', 'node_modules', 'vendor', '.git'], TRUE),
    ));
    $modules = [];
    foreach ($files as $file) {
      if (!str_ends_with($file->getFilename(), '.info.yml')) {
        continue;
      }
      $info = Yaml::decode(file_get_contents($file->getPathname())) ?: [];
      if (($info['type'] ?? '') === 'module') {
        $name = $file->getBasename('.info.yml');
        $modules[$name] = [$name, $file->getPathname()];
      }
    }
    ksort($modules);
    return $modules;
  }

}
