<?php

namespace Drupal\Tests\vactory_reminder\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_reminder\Services\ReminderQueueRunner;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the deprecated vactory_reminder.commands service.
 *
 * @group vactory_reminder
 * @group legacy
 */
#[RunTestsInSeparateProcesses]
class DeprecatedCommandsServiceTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'ultimate_cron',
    'vactory_reminder',
  ];

  /**
   * The service still runs the queue and announces its removal in 3.5.0.
   *
   * Its removal, announced for 3.4.0, was postponed to 3.5.0.
   */
  public function testDeprecatedServiceStillRunsTheQueue(): void {
    $this->installConfig(['vactory_reminder']);
    $this->expectDeprecation('The "vactory_reminder.commands" service is deprecated in vactory_starter_kit:3.3.0 and is removed from vactory_starter_kit:3.5.0. Use the "vactory_reminder.queue_runner" service instead.');
    $service = $this->container->get('vactory_reminder.commands');
    $this->assertInstanceOf(ReminderQueueRunner::class, $service);
    // No exception: the queue ran (it is empty here).
    $service->runReminderQueue(['time-limit' => 1]);
  }

}
