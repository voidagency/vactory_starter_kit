<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Consolidation\AnnotatedCommand\AnnotatedCommandFactory;
use Drupal\KernelTests\KernelTestBase;
use Drush\Config\DrushConfig;
use Drush\Runtime\ServiceManager;
use Drush\SiteAlias\ProcessManager;
use League\Container\Container as DrushContainer;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Drush builds the commands moved out of drush.services.yml (Redmine #71774).
 *
 * Runs the path of Drush after bootstrap (DrupalBoot8): discovery of each
 * enabled module's src/Drush/, then ServiceManager::instantiateServices(),
 * which builds each class with create() and the Drupal container. Drush drops
 * a class it cannot build without an error, so the test counts them.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class DrushCommandsBuildTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'text',
    'filter',
    'node',
    'serialization',
    'jsonapi',
    'migrate',
    'migrate_plus',
    'vactory_migrate',
    'vactory_notifications',
    'vactory_dynamic_field',
    'vactory_dynamic_field_dummy',
    'vactory_diff',
    'vactory_diff_config_client',
    'vactory_diff_content',
  ];

  /**
   * Command handlers built by Drush, by module.
   *
   * @var array
   */
  private array $handlers = [];

  /**
   * Commands built by Drush, with their names and aliases, by module.
   */
  private const EXPECTED = [
    'vactory_migrate' => [
      'vactory-migrate-rollback' => ['vmr'],
      'vactory-migrate-import' => ['vmim'],
    ],
    'vactory_notifications' => [
      'clear-expired-notifications' => ['cen'],
    ],
    'vactory_dynamic_field_dummy' => [
      'df-settings-examples-section' => ['vses'],
    ],
    'vactory_diff_config_client' => [
      'vactory_diff_config_compare' => ['vf-compare'],
    ],
    'vactory_diff_content' => [
      'vactory_diff_content_fetch' => ['vcd-fetch'],
    ],
  ];

  /**
   * Each command is discovered, built with its services, and keeps its name.
   */
  public function testDrushBuildsTheCommands(): void {
    $config = new DrushConfig();
    $manager = new ServiceManager($this->classLoader, $config, new NullLogger());
    // The services Drush injects into each command (ServiceManager::inflect).
    $drush = new DrushContainer();
    $drush->addShared('config', $config);
    $drush->addShared('logger', new NullLogger());
    $drush->addShared('process.manager', new ProcessManager());
    $drush->addShared('input', new ArrayInput([]));
    $output = new BufferedOutput();
    $drush->addShared('output', $output);
    $factory = new AnnotatedCommandFactory();
    $extensions = $this->container->get('extension.list.module');
    foreach (self::EXPECTED as $module => $expected) {
      $path = $this->root . '/' . $extensions->getPath($module) . '/src/Drush/';
      $classes = $manager->discoverModuleCommands([$path], '\\Drupal\\' . $module . '\\Drush');
      $this->assertNotEmpty($classes, $module . ': no command class discovered.');
      $handlers = $manager->instantiateServices($classes, $drush, $this->container);
      $this->assertCount(count($classes), $handlers, $module . ': Drush could not build a command class.');

      $commands = [];
      $this->handlers[$module] = $handlers;
      foreach ($handlers as $handler) {
        foreach ($factory->getCommandInfoListFromClass($handler) as $info) {
          if ($info->getName()) {
            $commands[$info->getName()] = $info->getAliases();
          }
        }
      }
      $this->assertSame($expected, array_intersect_key($commands, $expected), $module);
    }

    // The command built by Drush runs with its injected services.
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('notifications_entity');
    $this->handlers['vactory_notifications'][0]->clearNotificationsData();
    $this->assertStringContainsString('No expired notifications has been found', $output->fetch());
  }

  /**
   * The former classes still build, deprecated, until 3.5.0.
   */
  public function testFormerClassesAreDeprecated(): void {
    $former = [
      'Drupal\vactory_diff_config_client\Commands\ConfigCompareCommands' => ['vactory_diff_config_client.comparison'],
      'Drupal\vactory_diff_content\Commands\ContentDiffFetchCommands' => ['vactory_diff_content.service'],
      'Drupal\vactory_dynamic_field_dummy\Commands\DynamicFieldDummyCommands' => ['vactory_dynamic_field.vactory_provider_manager'],
      'Drupal\vactory_notifications\Commands\NotificationsDrushCommands' => ['entity_type.manager', 'logger.factory'],
    ];
    foreach ($former as $class => $services) {
      $new = str_replace('\Commands\\', '\Drush\Commands\\', $class);
      $this->expectUserDeprecationMessage($class . ' is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use ' . $new . ' instead. See https://github.com/voidagency/vactory_starter_kit/pull/1253');
      $instance = new $class(...array_map([$this->container, 'get'], $services));
      $this->assertInstanceOf($new, $instance);
    }
  }

}
