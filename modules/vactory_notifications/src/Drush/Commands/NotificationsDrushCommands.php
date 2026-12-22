<?php

namespace Drupal\vactory_notifications\Drush\Commands;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of vactory_notifications.
 *
 * Declared in src/Drush/Commands, the place Drush 12 and 13 look for them.
 */
class NotificationsDrushCommands extends DrushCommands {

  /**
   * Entity type service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerChannelFactory;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Drush command service constructor.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerChannelFactory,
    ConfigFactoryInterface $configFactory,
  ) {
    parent::__construct();
    $this->entityTypeManager = $entityTypeManager;
    $this->loggerChannelFactory = $loggerChannelFactory;
    $this->configFactory = $configFactory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('logger.factory'),
      $container->get('config.factory'),
    );
  }

  /**
   * Clear expired notifications data.
   *
   * @command clear-expired-notifications
   * @aliases cen
   *
   * @usage cen
   *   Clear expired notifications using batch mode.
   */
  public function clearNotificationsData($options = []) {
    $this->loggerChannelFactory->get('notifications_cleaner')
      ->info('Clearing expired notifications entities batch operations start');
    $this->output()->writeln('Clearing expired notifications entities batch operations start');

    $config = $this->configFactory->get('vactory_notifications.settings');
    $current_date = DrupalDateTime::createFromTimestamp(time(), new \DateTimeZone('UTC'));
    $diff_days = $config->get('notifications_lifetime') ?? 6;
    $current_date->modify("-{$diff_days} day");
    $relative_timestamp = $current_date->getTimestamp();
    $ids = $this->entityTypeManager->getStorage('notifications_entity')
      ->getQuery()
      ->condition('created', $relative_timestamp, '<=')
      ->accessCheck(FALSE)
      ->execute();
    if (!empty($ids)) {
      $ids_chunk = array_chunk($ids, 100);
      foreach ($ids_chunk as $ids) {
        $operations[] = [
          'vactory_notifications_batch_delete',
          [$ids],
        ];
      }
      if (!empty($operations)) {
        $batch = [
          'title'      => 'Process of cleaning expired notifications',
          'operations' => $operations,
          'finished'   => 'vactory_notification_clean_finished',
        ];
        batch_set($batch);
        drush_backend_batch_process();
        $this->output()->writeln('Clean expired notification entities batch operations end');
        $this->loggerChannelFactory->get('notifications_cleaner')
          ->info('Clean expired notification entities batch operations end');
      }
    }
    else {
      $this->output()->writeln('No expired notifications has been found');
      $this->loggerChannelFactory->get('notifications_cleaner')
        ->info('No expired notifications has been found');
    }
  }

}
