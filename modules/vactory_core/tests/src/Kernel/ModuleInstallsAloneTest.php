<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Component\Serialization\Yaml;
use Drupal\views\FieldAPIHandlerTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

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
 * a missing module breaks only at run time (Redmine #72855), and checks the
 * services its code gets by \Drupal::service() (Redmine #73151).
 *
 * @group vactory_core
 * @group dependencies
 */
#[RunTestsInSeparateProcesses]
class ModuleInstallsAloneTest extends ModuleInstallTestBase {

  /**
   * What the code of the module under test could not build.
   *
   * @var string[]
   */
  protected array $failures = [];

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
    $this->checkServiceCalls($module, $directory);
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
   * Checks the services the code of the module gets by \Drupal::service().
   *
   * A form or a hook that gets a service of an undeclared module this way is
   * built without error and fails only when it runs: the form of
   * vactory_dynamic_field_dummy asked for a service of vactory_dynamic_field
   * without declaring it (Redmine #73151). The literal identifiers of
   * \Drupal::service() in the code of the module (submodules and tests left
   * out) are looked up in the container. A call just after a check of a
   * module or a service (moduleExists(), hasService(), in the five lines
   * before) uses an optional module: left out. The calls known before this
   * check are listed in fixtures/module-service-calls-known.txt.
   */
  protected function checkServiceCalls(string $module, string $directory): void {
    $known = $this->knownServiceCalls()[$module] ?? [];
    foreach ($this->codeFiles($directory) as $file) {
      $lines = file($file);
      foreach ($lines as $index => $line) {
        if (!preg_match_all('/\\\\?Drupal::service\(\s*([\'"])([\w.\-]+)\1\s*\)/', $line, $calls)) {
          continue;
        }
        $before = implode('', array_slice($lines, max(0, $index - 5), min($index, 5) + 1));
        foreach ($calls[2] as $id) {
          if (!$this->container->has($id) && !in_array($id, $known, TRUE) && !preg_match('/(moduleExists|hasService)\(/', $before)) {
            $this->failures[] = 'service ' . $id . ', got in ' . substr($file, strlen($directory) + 1) . ':' . ($index + 1) . ': not defined.';
          }
        }
      }
    }
  }

  /**
   * Services got by \Drupal::service() without a declared module, known.
   *
   * @return string[][]
   *   Service identifiers, keyed by module.
   */
  protected function knownServiceCalls(): array {
    $known = [];
    foreach (file(dirname(__DIR__, 2) . '/fixtures/module-service-calls-known.txt') as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        [$module, $id] = array_map('trim', explode('|', $line));
        $known[$module][] = $id;
      }
    }
    return $known;
  }

  /**
   * The PHP files of a module, without those of its submodules and tests.
   *
   * @return string[]
   *   Paths.
   */
  protected function codeFiles(string $directory): array {
    $files = [];
    foreach (scandir($directory) as $name) {
      $path = $directory . '/' . $name;
      if (in_array($name, ['.', '..', 'tests', 'node_modules', 'vendor'], TRUE)) {
        continue;
      }
      if (is_dir($path)) {
        if (!glob($path . '/*.info.yml')) {
          array_push($files, ...$this->codeFiles($path));
        }
      }
      // *.api.php documents hooks: never run.
      elseif (preg_match('/\.(php|module|inc|install|theme)$/', $name) && !str_ends_with($name, '.api.php')) {
        $files[] = $path;
      }
    }
    return $files;
  }

  /**
   * Creates each plugin the module provides.
   *
   * Field types, widgets, formatters and migrate plugins are built for a
   * field or a migration, not alone: left out. So are the views handlers of a
   * field of the Field API: their constructor reads the entity type and the
   * field from the views data of a view (Redmine #72857).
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
        if ($provider === $module && !$this->isFieldApiViewsHandler($definition)) {
          $this->build('plugin ' . $id . ':' . $plugin_id, fn() => $manager->createInstance($plugin_id, []));
        }
      }
    }
  }

  /**
   * Whether the plugin is a views handler of a field of the Field API.
   */
  protected function isFieldApiViewsHandler(mixed $definition): bool {
    $class = is_array($definition) ? $definition['class'] ?? '' : $definition->getClass();
    if (!is_string($class) || !class_exists($class)) {
      return FALSE;
    }
    foreach ([$class, ...array_values(class_parents($class))] as $ancestor) {
      if (in_array(FieldAPIHandlerTrait::class, class_uses($ancestor), TRUE)) {
        return TRUE;
      }
    }
    return FALSE;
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

}
