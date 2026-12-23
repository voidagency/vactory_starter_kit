<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Config\Schema\SchemaCheckTrait;
use Drupal\views\FieldAPIHandlerTrait;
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
class ModuleInstallsAloneTest extends ModuleInstallTestBase {

  use SchemaCheckTrait;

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
    [$new, $stale] = $this->configSchemaFailures(dirname($info_file));
    $this->assertSame([], $new, 'The config shipped by ' . $module . ' follows its schema, or is listed in tests/fixtures/module-config-schema-known-failures.txt with a ticket.');
    $this->assertSame([], $stale, 'These lines are fixed: remove them from tests/fixtures/module-config-schema-known-failures.txt.');
  }

  /**
   * Checks the config shipped by the module against the schema of the site.
   *
   * ShippedConfigSchemaTest checks the modules enabled on the site of the CI
   * only; here every module is checked, with the schema of the modules it
   * declares (Redmine #73028). Only the files of config/install, and those of
   * config/optional that were installed.
   *
   * @return string[][]
   *   The new failures ("file | key | error", the path relative to the
   *   profile), and the known failures of the module that no longer fail.
   */
  protected function configSchemaFailures(string $directory): array {
    $typed_config = $this->container->get('config.typed');
    $root = dirname(__DIR__, 5);
    $failures = [];
    $files = [];
    foreach (['install', 'optional'] as $sub) {
      foreach (glob($directory . '/config/' . $sub . '/*.yml') ?: [] as $file) {
        $name = basename($file, '.yml');
        if ($sub === 'optional' && $this->config($name)->isNew()) {
          continue;
        }
        $relative = substr($file, strlen($root) + 1);
        $files[$relative] = TRUE;
        if (!$typed_config->hasConfigSchema($name)) {
          $failures[] = $relative . ' | (no schema) | missing schema';
          continue;
        }
        $result = $this->checkConfigSchema($typed_config, $name, Yaml::decode(file_get_contents($file)) ?: []);
        foreach (is_array($result) ? $result : [] as $key => $error) {
          $failures[] = $relative . ' | ' . $key . ' | ' . $error;
        }
      }
    }
    $known = $this->fixtureLines('module-config-schema-known-failures.txt');
    $new = array_values(array_diff($failures, $known));
    $stale = array_values(array_filter(
      array_diff($known, $failures),
      fn(string $line) => isset($files[strstr($line, ' | ', TRUE)]),
    ));
    return [$new, $stale];
  }

  /**
   * The lines of a fixture file, without comments and blank lines.
   *
   * @return string[]
   *   The lines.
   */
  protected function fixtureLines(string $name): array {
    $file = dirname(__DIR__, 2) . '/fixtures/' . $name;
    return array_values(array_filter(array_map('trim', file($file)), fn($line) => $line !== '' && !str_starts_with($line, '#')));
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
