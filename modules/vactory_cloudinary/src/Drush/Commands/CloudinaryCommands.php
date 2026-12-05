<?php

namespace Drupal\vactory_cloudinary\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Drush commands of vactory_cloudinary.
 *
 * Declared in src/Drush/Commands, the place Drush 12 and 13 look for them.
 */
class CloudinaryCommands extends DrushCommands {
  use StringTranslationTrait;

  /**
   * Scheme of the files stored on cloudinary.
   */
  const CLOUDINARY_SCHEME = 'cloudinary://';

  /**
   * Scheme of the public files.
   */
  const PUBLIC_SCHEME = 'public://';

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
   * Drush command service constructor.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LoggerChannelFactoryInterface $loggerChannelFactory,
  ) {
    parent::__construct();
    $this->entityTypeManager = $entityTypeManager;
    $this->loggerChannelFactory = $loggerChannelFactory;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Move existing public files to cloudinary.
   *
   * @command move-to-cloudinary
   * @aliases mtc
   * @options test-file
   *  For testing script with the given file ID
   * @options batch-mode
   *  Execute drush command in batch mode.
   * @options source
   *  Specify the migration source, by default the source is drupal
   *  if you wish recover back files from cloudinary then set source to
   *  cloudinary.
   *
   * @usage mtc
   * @usage mtc --test-file=123
   *   Move the test file with 123 to cloudinary.
   * @usage mtc --source=cloudinary
   *   Move files from cloudinary to Drupal file system.
   * @usage mtc --batch-mode
   *   Move files from Drupal file system to cloudinary using batch mode.
   */
  public function movePublicFiles(
    $options = [
      'test-file' => '',
      'batch-mode' => FALSE,
      'source' => 'drupal',
    ],
  ) {
    if (!\Drupal::moduleHandler()->moduleExists('cloudinary')) {
      $this->output()->writeln('You have to enable and configure cloudinary module.');
      return;
    }
    $this->loggerChannelFactory->get('vactory_cloudinary')
      ->info('Moving public files batch operations start');
    $this->output()->writeln('Moving public files batch operations start...');
    $source = $options['source'];
    $fids = $this->loadFileIds($source);
    if (!empty($options['test-file'])) {
      $fids = [$options['test-file']];
    }
    if (empty($fids)) {
      $this->output()->writeln('No files has been found');
      $this->loggerChannelFactory->get('vactory_cloudinary')
        ->info('No files has been found');
      return;
    }
    if ($options['batch-mode']) {
      $this->moveFilesInBatch($fids, $source);
      return;
    }
    $this->moveFiles($fids, $source);
  }

  /**
   * Returns the IDs of the image files stored on the source.
   *
   * @param string $source
   *   Files stored on cloudinary with "cloudinary", else the public files.
   *
   * @return array
   *   File IDs, empty if they could not be loaded.
   */
  protected function loadFileIds(string $source): array {
    $scheme = $source === 'cloudinary' ? static::CLOUDINARY_SCHEME : static::PUBLIC_SCHEME;
    try {
      return $this->entityTypeManager->getStorage('file')->getQuery()
        ->condition('status', '1')
        ->condition('type', 'image')
        ->condition('uri', $scheme . '%', 'LIKE')
        ->accessCheck(FALSE)
        ->execute();
    }
    catch (\Exception $e) {
      $this->output()->writeln($e);
      $this->loggerChannelFactory->get('vactory_cloudinary')
        ->warning('Error while loading files: @e', ['@e' => $e]);
      return [];
    }
  }

  /**
   * Moves the files in a batch, one operation per file.
   *
   * @param array $fids
   *   File IDs.
   * @param string $source
   *   Migration source.
   */
  protected function moveFilesInBatch(array $fids, string $source): void {
    $operations = [];
    foreach ($fids as $fid) {
      $operations[] = [
        'vactory_cloudinary_batch_process',
        [
          $fid,
          'Moving file of ID ' . $fid . ' ...',
          $source,
        ],
      ];
    }
    batch_set([
      'title' => 'Process of moving public file to cloudinary',
      'operations' => $operations,
      'finished' => 'vactory_cloudinary_move_file_finished',
    ]);
    drush_backend_batch_process();
    $this->output()->writeln('Moving public files batch operations end.');
    $this->loggerChannelFactory->get('vactory_cloudinary')
      ->info('Moving public files batch operations end.');
  }

  /**
   * Moves the files one after the other, then prints the statistics.
   *
   * @param array $fids
   *   File IDs.
   * @param string $source
   *   Migration source.
   */
  protected function moveFiles(array $fids, string $source): void {
    $files = $this->entityTypeManager->getStorage('file')->loadMultiple($fids);
    $statistics = [
      'public_files_count' => 0,
      'moved_files_count' => 0,
      'remained_files_count' => 0,
    ];
    foreach ($files as $file) {
      vactory_cloudinary_move_file($file, $source, $statistics, $this->output());
    }
    $this->output()->writeln('<info>-------------------------------------------</info>');
    $this->output()->writeln('<info>Total public files: ' . $statistics['public_files_count'] . '</info>');
    $this->output()->writeln('<info>Moved files: ' . $statistics['moved_files_count'] . '</info>');
    $this->output()->writeln('<info>Remaining files: ' . $statistics['remained_files_count'] . '</info>');
    $this->output()->writeln('<info>-------------------------------------------</info>');
  }

}
