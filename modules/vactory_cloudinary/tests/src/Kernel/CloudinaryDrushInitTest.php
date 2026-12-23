<?php

namespace Drupal\Tests\vactory_cloudinary\Kernel;

use Cloudinary\Configuration\Configuration;
use Cloudinary\Exception\ConfigurationException;
use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Consolidation\AnnotatedCommand\AnnotationData;
use Consolidation\AnnotatedCommand\CommandData;
use Consolidation\AnnotatedCommand\Hooks\HookManager;
use Drupal\KernelTests\KernelTestBase;
use Drush\Config\DrushConfig;
use Drush\Runtime\ServiceManager;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Cloudinary SDK is configured before a Drush command (Redmine #72741).
 *
 * The cloudinary_sdk module configures the SDK on each web request, an event
 * Drush never dispatches: a Drush command that loads or saves a cloudinary://
 * file failed with "Invalid configuration" (drush updb, for example). The
 * command files of the module are discovered and their hooks registered as
 * Drush does after bootstrap, then the pre-command hooks of a command are run.
 *
 * @group vactory_cloudinary
 */
#[RunTestsInSeparateProcesses]
class CloudinaryDrushInitTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'text',
    'filter',
    'serialization',
    'views',
    'token',
    'file_entity',
    'cloudinary_sdk',
    'cloudinary_stream_wrapper',
    'vactory_cloudinary',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('cloudinary_sdk.settings')
      ->set('cloudinary_sdk_cloud_name', 'vactory-test')
      ->set('cloudinary_sdk_api_key', '123456789012345')
      ->set('cloudinary_sdk_api_secret', 'not-a-secret')
      ->save();
    // A Drush process: no web request, nothing has configured the SDK.
    Configuration::instance()->init();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    Configuration::instance()->init();
    parent::tearDown();
  }

  /**
   * A Drush command finds the SDK configured.
   */
  public function testDrushCommandConfiguresSdk(): void {
    $this->assertSdkNotConfigured();
    $this->runPreCommandHooks('updatedb:batch-process');
    Configuration::instance()->validate();
    $this->assertSame('vactory-test', Configuration::instance()->cloud->cloudName);
    $this->assertSame('123456789012345', Configuration::instance()->cloud->apiKey);
  }

  /**
   * Without Cloudinary settings, the hook does nothing and raises no error.
   */
  public function testNoErrorWithoutSettings(): void {
    $this->config('cloudinary_sdk.settings')->delete();
    $this->runPreCommandHooks('php:eval');
    $this->assertSdkNotConfigured();
  }

  /**
   * Runs the pre-command hooks registered by the module for a command.
   *
   * @param string $command
   *   The name of the Drush command.
   */
  protected function runPreCommandHooks(string $command): void {
    $path = $this->root . '/' . $this->container->get('extension.list.module')->getPath('vactory_cloudinary') . '/src/Drush';
    $manager = new ServiceManager($this->classLoader, new DrushConfig(), new NullLogger());
    $classes = $manager->discoverModuleCommands([$path], '\Drupal\vactory_cloudinary\Drush');
    $factory = new AnnotatedCommandFactory();
    foreach ($classes as $class) {
      $instance = method_exists($class, 'create') ? $class::create($this->container) : new $class();
      $factory->createCommandsFromClass($instance);
    }
    $hooks = $factory->hookManager()->getHooks([$command], [HookManager::PRE_COMMAND_HOOK]);
    $command_data = new CommandData(new AnnotationData(), new ArrayInput([]), new NullOutput());
    foreach ($hooks as $hook) {
      $hook($command_data);
    }
  }

  /**
   * Asserts the SDK is not configured.
   */
  protected function assertSdkNotConfigured(): void {
    try {
      Configuration::instance()->validate();
      $this->fail('The Cloudinary SDK should not be configured.');
    }
    catch (ConfigurationException) {
      $this->addToAssertionCount(1);
    }
  }

}
