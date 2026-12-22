<?php

namespace Drupal\vactory_core\Drush\Commands;

use Consolidation\OutputFormatters\StructuredData\RowsOfFields;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\file\FileInterface;
use Drupal\vactory_core\Services\SvgSanitizer;
use Drush\Commands\DrushCommands;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Lists and sanitizes the SVG files saved before the upload sanitization.
 *
 * Since Redmine #72254 every new SVG is sanitized on upload; the files saved
 * before are left as they are by the update. This command finds them among
 * the managed files and sanitizes them with the same service as the uploads.
 */
final class SvgSanitizeCommands extends DrushCommands {

  /**
   * Status of a file that the sanitizer changes.
   */
  public const SANITIZE = 'sanitize';

  /**
   * Status of a file that cannot be read, or not as an SVG: left as is.
   */
  public const UNREADABLE = 'unreadable';

  /**
   * Status of a file that should be sanitized but could not be written.
   */
  public const ERROR = 'error';

  /**
   * Default folder of the copies of the original files.
   */
  public const BACKUP_DIR = 'temporary://vactory_core_svg_sanitize';

  /**
   * Number of file entities loaded at once.
   */
  private const CHUNK = 50;

  /**
   * The vactory_core logger: one line per file written.
   */
  private LoggerInterface $channel;

  /**
   * Constructs a SvgSanitizeCommands object.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly FileSystemInterface $fileSystem,
    private readonly SvgSanitizer $svgSanitizer,
    LoggerChannelFactoryInterface $loggerFactory,
  ) {
    parent::__construct();
    $this->channel = $loggerFactory->get('vactory_core');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('file_system'),
      $container->get('vactory_core.svg_sanitizer'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Lists, then sanitizes, the SVG files already saved.
   *
   * Without --apply, nothing is written: the SVG files that the sanitizer
   * would change are listed with what it would remove, and the files that
   * cannot be read are listed too. With --apply, each listed file is
   * rewritten in place (same fid, same URI, size updated), after a copy of
   * the original in --backup-dir; an unreadable file is left as is. A file
   * from which nothing would be removed is not listed and never rewritten.
   *
   * @command vactory:svg-sanitize
   * @option apply Rewrite the listed files. Without it, nothing is written.
   * @option fid Only these file ids, separated by commas.
   * @option limit Check at most this number of SVG files (0: all).
   * @option backup-dir Folder (URI or path) of the copies of the original files, or "none" for no copy.
   * @field-labels
   *   fid: fid
   *   uri: URI
   *   status: Status
   *   removed: Removed
   *   backup: Backup
   * @default-fields fid,uri,status,removed,backup
   * @usage drush vactory:svg-sanitize
   *   Lists the SVG files that would be sanitized, writes nothing.
   * @usage drush vactory:svg-sanitize --apply
   *   Sanitizes them, after a copy of each original.
   * @usage drush vactory:svg-sanitize --fid=12,15 --apply
   *   Sanitizes files 12 and 15 only.
   */
  public function svgSanitize(
    array $options = [
      'apply' => FALSE,
      'fid' => self::REQ,
      'limit' => 0,
      'backup-dir' => self::BACKUP_DIR,
      'format' => 'table',
    ],
  ): RowsOfFields {
    $apply = !empty($options['apply']);
    $backup_dir = $options['backup-dir'] ?: self::BACKUP_DIR;
    if ($backup_dir === 'none') {
      $backup_dir = NULL;
    }
    $fids = $this->svgFileIds($options['fid'] ?? NULL, (int) $options['limit']);
    $rows = [];
    foreach (array_chunk($fids, self::CHUNK) as $chunk) {
      $storage = $this->entityTypeManager->getStorage('file');
      $files = array_filter($storage->loadMultiple($chunk), [$this->svgSanitizer, 'isSvg']);
      foreach ($files as $file) {
        $row = $this->check($file, $apply, $backup_dir);
        if ($row) {
          $rows[] = $row;
        }
      }
      $storage->resetCache($chunk);
    }
    $this->summarize(count($fids), $rows, $apply);
    return new RowsOfFields($rows);
  }

  /**
   * Returns the ids of the SVG managed files.
   *
   * @param string|null $fid_option
   *   The --fid option: ids separated by commas.
   * @param int $limit
   *   The --limit option: 0 for all.
   *
   * @return int[]
   *   The file ids, in ascending order.
   */
  private function svgFileIds(?string $fid_option, int $limit): array {
    $query = $this->entityTypeManager->getStorage('file')->getQuery()
      ->accessCheck(FALSE)
      ->sort('fid');
    $query->condition($query->orConditionGroup()
      ->condition('filemime', 'image/svg+xml')
      ->condition('filename', '%.svg', 'LIKE')
      ->condition('uri', '%.svg', 'LIKE'));
    if ($fid_option !== NULL && $fid_option !== '') {
      $query->condition('fid', array_map('intval', explode(',', $fid_option)), 'IN');
    }
    if ($limit > 0) {
      $query->range(0, $limit);
    }
    return array_map('intval', array_values($query->execute()));
  }

  /**
   * Checks one file, and sanitizes it with --apply.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param bool $apply
   *   Whether to write.
   * @param string|null $backup_dir
   *   The folder of the copies, or NULL for no copy.
   *
   * @return array|null
   *   The output row, or NULL if nothing would be removed.
   */
  private function check(FileInterface $file, bool $apply, ?string $backup_dir): ?array {
    $row = [
      'fid' => (int) $file->id(),
      'uri' => $file->getFileUri(),
      'status' => self::UNREADABLE,
      'removed' => '',
      'backup' => '',
    ];
    $dirty = @file_get_contents($file->getFileUri());
    $result = $dirty === FALSE ? NULL : $this->svgSanitizer->sanitize($dirty);
    $row['removed'] = $this->removed($result);
    if ($result && $result['clean'] !== FALSE) {
      if (!$result['issues']) {
        // Nothing would be removed: not listed, never rewritten.
        return NULL;
      }
      $row['status'] = self::SANITIZE;
      if ($apply) {
        $this->write($file, $dirty, $result, $backup_dir, $row);
      }
    }
    return $row;
  }

  /**
   * Describes what the sanitizer removes, or why the file is unreadable.
   *
   * @param array|null $result
   *   The result of SvgSanitizer::sanitize(), NULL if the file was not read.
   *
   * @return string
   *   The text of the "removed" column.
   */
  private function removed(?array $result): string {
    if ($result === NULL) {
      return 'File missing or not readable.';
    }
    $summary = implode('; ', $this->summary($result['issues']));
    return $result['clean'] === FALSE ? 'Not a valid SVG: ' . $summary : $summary;
  }

  /**
   * Rewrites one file with its sanitized content.
   *
   * @param \Drupal\file\FileInterface $file
   *   The file.
   * @param string $dirty
   *   The original content.
   * @param array $result
   *   The result of SvgSanitizer::sanitize().
   * @param string|null $backup_dir
   *   The folder of the copies, or NULL for no copy.
   * @param array $row
   *   The output row, completed with the backup or the error.
   */
  private function write(FileInterface $file, string $dirty, array $result, ?string $backup_dir, array &$row): void {
    if ($backup_dir !== NULL) {
      $backup = $this->backup($file, $dirty, $backup_dir);
      if ($backup === NULL) {
        $row['status'] = self::ERROR;
        $row['removed'] = 'Copy of the original failed in ' . $backup_dir . ': file left as is.';
        return;
      }
      $row['backup'] = $backup;
    }
    if (@file_put_contents($file->getFileUri(), $result['clean']) === FALSE) {
      $row['status'] = self::ERROR;
      $row['removed'] = 'File not writable: left as is.';
      return;
    }
    $file->setSize(strlen($result['clean']));
    $file->save();
    $this->channel->notice('SVG file sanitized by drush vactory:svg-sanitize: @count element(s) or attribute(s) removed (fid @fid, @uri, copy: @backup).', [
      '@count' => count($result['issues']),
      '@fid' => $file->id(),
      '@uri' => $file->getFileUri(),
      '@backup' => $row['backup'] ?: 'none',
    ]);
  }

  /**
   * Copies the original content of a file in the backup folder.
   *
   * @return string|null
   *   The URI of the copy, or NULL on failure.
   */
  private function backup(FileInterface $file, string $dirty, string $backup_dir): ?string {
    if (!$this->fileSystem->prepareDirectory($backup_dir, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS)) {
      return NULL;
    }
    $name = $file->id() . '-' . basename($file->getFileUri());
    try {
      return $this->fileSystem->saveData($dirty, rtrim($backup_dir, '/') . '/' . $name, FileExists::Rename);
    }
    catch (\Exception) {
      return NULL;
    }
  }

  /**
   * Summarizes the messages of the library: each distinct one, with a count.
   *
   * @param string[] $issues
   *   The messages.
   *
   * @return string[]
   *   For example "Suspicious tag 'script'" or "Suspicious attribute
   *   'onload' (x3)".
   */
  private function summary(array $issues): array {
    $lines = [];
    foreach (array_count_values($issues) as $message => $count) {
      $lines[] = $count > 1 ? $message . ' (x' . $count . ')' : (string) $message;
    }
    return $lines;
  }

  /**
   * Logs the counts.
   *
   * @param int $checked
   *   Number of SVG files checked.
   * @param array[] $rows
   *   The output rows.
   * @param bool $apply
   *   Whether the files were written.
   */
  private function summarize(int $checked, array $rows, bool $apply): void {
    $counts = array_count_values(array_column($rows, 'status')) + [
      self::SANITIZE => 0,
      self::UNREADABLE => 0,
      self::ERROR => 0,
    ];
    $this->logger()?->notice(dt('@mode: @checked SVG file(s) checked, @sanitize @verb, @unreadable unreadable and @error not written (left as is).@hint', [
      '@mode' => $apply ? 'Applied' : 'Dry run',
      '@checked' => $checked,
      '@sanitize' => $counts[self::SANITIZE],
      '@verb' => $apply ? 'sanitized' : 'to sanitize',
      '@unreadable' => $counts[self::UNREADABLE],
      '@error' => $counts[self::ERROR],
      '@hint' => $apply || !$counts[self::SANITIZE] ? '' : ' Run again with --apply to write them.',
    ]));
  }

}
