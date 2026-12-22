<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Plugin\PluginManagerInterface;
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
 * the code needs too (Redmine #71392, #73043). After the install, it builds
 * the services, route controllers and forms, and plugins of the module, which
 * a missing module breaks only at run time (Redmine #72855).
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
   * What the code of the module under test could not build.
   *
   * @var string[]
   */
  protected array $failures = [];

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
    if (!in_array($module, $this->knownCodeFailures(), TRUE)) {
      $this->assertSame([], $this->codeFailures($module, dirname($info_file)), 'The code of ' . $module . ' runs with the modules it declares.');
    }
  }

  /**
   * Builds what the code of the module gets from the container.
   *
   * A service, a controller, a form or a plugin that asks for a service, a
   * class or an interface of a module not declared installs without error and
   * fails only when it is built: on the page, the cron or the command that
   * uses it (Redmine #72855, #71512). Built here, after the install, with the
   * declared modules only.
   *
   * @return string[]
   *   What could not be built, with the error.
   */
  protected function codeFailures(string $module, string $directory): array {
    $this->failures = [];
    $this->buildServices($this->yaml($directory . '/' . $module . '.services.yml')['services'] ?? []);
    $this->buildRoutes($this->yaml($directory . '/' . $module . '.routing.yml'));
    $this->buildPlugins($module);
    return $this->failures;
  }

  /**
   * Gets each service the module defines.
   */
  protected function buildServices(array $services): void {
    foreach ($services as $id => $definition) {
      if (is_array($definition) && empty($definition['abstract']) && $this->container->has($id)) {
        $this->build('service ' . $id, fn() => $this->container->get($id));
      }
    }
  }

  /**
   * Builds the form, the controller and the title callback of each route.
   */
  protected function buildRoutes(array $routes): void {
    $class_resolver = $this->container->get('class_resolver');
    foreach ($routes as $name => $route) {
      $defaults = is_array($route) ? $route['defaults'] ?? [] : [];
      foreach (['_form', '_controller', '_title_callback'] as $key) {
        $definition = $defaults[$key] ?? NULL;
        if (!is_string($definition)) {
          continue;
        }
        // "service:method", or a class with or without "::method".
        $this->build('route ' . $name, !str_contains($definition, '::') && substr_count($definition, ':') === 1
          ? fn() => $this->container->get(explode(':', $definition)[0])
          : fn() => $class_resolver->getInstanceFromDefinition(explode('::', $definition)[0]));
      }
    }
  }

  /**
   * Creates each plugin the module provides.
   *
   * Field types, widgets, formatters and migrate plugins are built for a
   * field or a migration, not alone: left out.
   */
  protected function buildPlugins(string $module): void {
    foreach ($this->container->getServiceIds() as $id) {
      if (!str_starts_with($id, 'plugin.manager.') || preg_match('/^plugin\.manager\.(field|migrate)\./', $id)) {
        continue;
      }
      $manager = $this->container->get($id);
      $definitions = [];
      if ($manager instanceof PluginManagerInterface) {
        $this->build('plugins of ' . $id, function () use ($manager, &$definitions) {
          $definitions = $manager->getDefinitions();
        });
      }
      foreach ($definitions as $plugin_id => $definition) {
        $provider = is_array($definition) ? $definition['provider'] ?? NULL : $definition->getProvider();
        if ($provider === $module) {
          $this->build('plugin ' . $id . ':' . $plugin_id, fn() => $manager->createInstance($plugin_id, []));
        }
      }
    }
  }

  /**
   * Runs a builder; an error is kept as a failure.
   */
  protected function build(string $what, callable $builder): void {
    try {
      $builder();
    }
    catch (\Throwable $e) {
      $this->failures[] = $what . ': ' . get_class($e) . ': ' . $e->getMessage();
    }
  }

  /**
   * Modules whose code fails for another reason, each with its ticket.
   *
   * @return string[]
   *   Module names.
   */
  protected function knownCodeFailures(): array {
    $file = dirname(__DIR__, 2) . '/fixtures/module-code-known-failures.txt';
    $lines = array_filter(array_map('trim', file($file)), fn($line) => $line !== '' && !str_starts_with($line, '#'));
    return array_map(fn($line) => trim(explode('|', $line)[0]), $lines);
  }

  /**
   * The content of a YAML file of the module, if it exists.
   */
  protected function yaml(string $file): array {
    return is_file($file) ? Yaml::decode(file_get_contents($file)) ?: [] : [];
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
