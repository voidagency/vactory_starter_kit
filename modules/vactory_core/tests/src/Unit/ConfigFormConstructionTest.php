<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Tests\UnitTestCase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Each config form of the profile is built with config.typed (#72204).
 *
 * Since Drupal 11, ConfigFormBase::__construct() requires the typed config
 * manager (config.typed) as its second argument. A form whose constructor
 * still passes the config factory alone is a fatal error when its page is
 * opened; Drupal 10.3 accepts the argument. A form that never calls the parent
 * constructor has no typed config manager either (#config_target validation
 * then fails).
 *
 * Each subclass of ConfigFormBase found in the profile (modules, sub-modules
 * and the profile src/) is built by its create(), as the form builder does,
 * with a container that returns a mock of each constructor parameter, in
 * order. The typed config manager must then be set.
 *
 * @group vactory_core
 */
class ConfigFormConstructionTest extends UnitTestCase {

  /**
   * Each config form of the profile receives the typed config manager.
   */
  public function testConfigFormsReceiveTypedConfigManager(): void {
    $forms = $this->profileConfigForms();
    // Guard against a discovery that finds nothing and passes.
    $this->assertGreaterThan(50, count($forms), 'Config forms of the profile are discovered.');
    $failures = [];
    foreach ($forms as $class) {
      $failures[] = $this->constructionFailure($class);
    }
    $this->assertSame([], array_values(array_filter($failures)), 'Pass config.typed to ConfigFormBase::__construct(), from create() and the constructor.');
  }

  /**
   * Returns the concrete config forms of the profile.
   *
   * @return string[]
   *   Class names.
   */
  protected function profileConfigForms(): array {
    $profile = dirname(__DIR__, 5);
    $forms = [];
    $files = new \RegexIterator(
      new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS)),
      '#/src/.*Form.*\.php$#'
    );
    foreach ($files as $file) {
      $class = $this->formClass(file_get_contents($file->getPathname()));
      if ($class && class_exists($class) && is_subclass_of($class, ConfigFormBase::class) && !(new \ReflectionClass($class))->isAbstract()) {
        $forms[] = $class;
      }
    }
    sort($forms);
    return $forms;
  }

  /**
   * Returns the class of a form file, or NULL if it declares no form class.
   *
   * @param string $source
   *   The PHP source of the file.
   *
   * @return string|null
   *   The fully qualified class name.
   */
  protected function formClass(string $source): ?string {
    if (!preg_match('/^namespace\s+(Drupal\\\\[\w\\\\]+);/m', $source, $namespace)
      || !preg_match('/^(?:abstract\s+|final\s+)?class\s+(\w+)\s+extends\s+\\\\?[\w\\\\]*Form\w*/m', $source, $class)) {
      return NULL;
    }
    return $namespace[1] . '\\' . $class[1];
  }

  /**
   * Builds a form by its create() and returns why it is wrong, or NULL.
   *
   * @param string $class
   *   The form class.
   *
   * @return string|null
   *   The failure, or NULL if the form is built with config.typed.
   */
  protected function constructionFailure(string $class): ?string {
    try {
      $form = $class::create($this->containerFor($class));
    }
    catch (\OutOfRangeException) {
      // create() asks for services after the constructor had them all
      // ($instance = parent::create($container), then more services): the
      // constructor got each of its parameters.
      return NULL;
    }
    catch (\Throwable $e) {
      return $class . ': ' . get_class($e) . ': ' . $e->getMessage();
    }
    $property = new \ReflectionProperty(ConfigFormBase::class, 'typedConfigManager');
    $typed = $property->isInitialized($form) ? $property->getValue($form) : NULL;
    return $typed instanceof TypedConfigManagerInterface ? NULL : $class . ': config.typed is not passed to ConfigFormBase::__construct().';
  }

  /**
   * Returns a container that gives a mock of each constructor parameter.
   *
   * The n-th service asked for is a mock of the type of the n-th parameter
   * of the constructor: create() passes its services in that order. A
   * service asked for after the last parameter throws \OutOfRangeException.
   *
   * @param string $class
   *   The form class.
   *
   * @return \Symfony\Component\DependencyInjection\ContainerInterface
   *   The container.
   */
  protected function containerFor(string $class): ContainerInterface {
    $services = array_map(
      fn(\ReflectionParameter $parameter) => $this->serviceMock($this->parameterClass($parameter)),
      (new \ReflectionClass($class))->getConstructor()->getParameters()
    );
    $container = $this->createMock(ContainerInterface::class);
    // ConfigFormBase::create() autowires the constructor (Drupal 11).
    $container->method('has')->willReturn(TRUE);
    $container->method('get')->willReturnCallback(function (string $id) use (&$services) {
      if (!$services) {
        throw new \OutOfRangeException($id);
      }
      return array_shift($services);
    });
    return $container;
  }

  /**
   * Returns the class or interface of a constructor parameter.
   *
   * The typed config manager parameter of ConfigFormBase::__construct() has
   * no type in Drupal 10.
   *
   * @param \ReflectionParameter $parameter
   *   The parameter.
   *
   * @return string|null
   *   The class or interface, or NULL for a parameter that is not an object.
   */
  protected function parameterClass(\ReflectionParameter $parameter): ?string {
    $type = $parameter->getType();
    if ($type instanceof \ReflectionNamedType && !$type->isBuiltin()) {
      return $type->getName();
    }
    return $parameter->getName() === 'typedConfigManager' ? TypedConfigManagerInterface::class : NULL;
  }

  /**
   * Returns a mock of a class or interface.
   *
   * Config and entity storages return empty values: some constructors read
   * the settings or load the views.
   *
   * @param string|null $name
   *   The class or interface.
   *
   * @return object|null
   *   The mock, or NULL for a parameter that is not an object.
   */
  protected function serviceMock(?string $name): ?object {
    $mock = $name ? $this->createMock($name) : NULL;
    if ($mock instanceof ConfigFactoryInterface) {
      $mock->method('get')->willReturn($this->createMock(ImmutableConfig::class));
      $mock->method('getEditable')->willReturn($this->createMock(Config::class));
    }
    if ($mock instanceof EntityTypeManagerInterface) {
      $storage = $this->createMock(EntityStorageInterface::class);
      $storage->method('loadMultiple')->willReturn([]);
      $storage->method('loadByProperties')->willReturn([]);
      $mock->method('getStorage')->willReturn($storage);
    }
    return $mock;
  }

}
