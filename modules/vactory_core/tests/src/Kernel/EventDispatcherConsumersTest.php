<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_decoupled\MediaFilesManager;
use Drupal\vactory_notifications\Services\VactoryNotificationsService;
use Drupal\vactory_points\Services\VactoryPointsManager;
use Drupal\vactory_sondage\Services\SondageManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Services of the profile that receive the event dispatcher are built.
 *
 * They were typed on ContainerAwareEventDispatcher, removed from the core in
 * Drupal 11.4: building them failed (TypeError), and with
 * vactory_notifications enabled every node form answered 500 (Redmine
 * #72350).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class EventDispatcherConsumersTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_notifications',
    'vactory_points',
    'vactory_sondage',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // Argument of the sondage manager, from vactory_decoupled, which is not
    // installed here: replaced by a mock in the test.
    $container->register('vacory_decoupled.media_file_manager', MediaFilesManager::class)
      ->setSynthetic(TRUE);
  }

  /**
   * Each service is built by the container with the core event dispatcher.
   */
  public function testServicesAreBuilt(): void {
    $this->container->set('vacory_decoupled.media_file_manager', $this->createMock(MediaFilesManager::class));
    $services = [
      'vactory_notifications.manager' => VactoryNotificationsService::class,
      'vactory_points.manager' => VactoryPointsManager::class,
      'vactory_sondage.manager' => SondageManager::class,
    ];
    foreach ($services as $id => $class) {
      $this->assertInstanceOf($class, $this->container->get($id), $id);
    }
  }

}
