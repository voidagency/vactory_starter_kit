<?php

namespace Drupal\vactory_webform_auto_export\Controller;

/**
 * Sends the export files by SFTP, with phpseclib.
 *
 * The profile does not require phpseclib: a site that sends its exports by
 * SFTP requires it (composer require phpseclib/phpseclib:^3.0). phpseclib 3
 * (phpseclib3\Net\SFTP) is used; phpseclib 2 (phpseclib\Net\SFTP) is still
 * accepted. Until 3.4.1 only the phpseclib 2 API was used, and the send
 * failed with a fatal error on a site with phpseclib 3 or without phpseclib
 * (Redmine #71572).
 */
class SFTPController {

  /**
   * SFTP classes supported, by order of preference.
   */
  public const SFTP_CLASSES = [
    'phpseclib3\Net\SFTP',
    'phpseclib\Net\SFTP',
  ];

  /**
   * Returns the SFTP class of the installed phpseclib, or NULL.
   */
  public static function sftpClass(): ?string {
    foreach (static::SFTP_CLASSES as $class) {
      if (class_exists($class)) {
        return $class;
      }
    }
    return NULL;
  }

  // phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps

  /**
   * Sends a file via SFTP.
   *
   * @param array $sftp_details
   *   Keys host, username, password and destination (remote directory).
   * @param string $source_path
   *   The local file, or its content with the string mode of phpseclib.
   * @param string $file_name
   *   The name of the remote file, in the destination directory.
   * @param int|null $mode
   *   The phpseclib put() mode; NULL for SFTP::SOURCE_LOCAL_FILE.
   *
   * @return bool
   *   TRUE if the file was sent. Failures are logged.
   */
  public static function send_file($sftp_details, $source_path, $file_name, $mode = NULL) {
    $logger = \Drupal::logger('webform_auto_exports');
    $class = static::sftpClass();
    if ($class === NULL) {
      $logger->error('SFTP export not sent: phpseclib is not installed (composer require phpseclib/phpseclib:^3.0).');
      return FALSE;
    }
    $mode ??= $class::SOURCE_LOCAL_FILE;

    try {
      $sftp = new $class($sftp_details['host']);
      if (!$sftp->login($sftp_details['username'], $sftp_details['password'])) {
        // Until 3.4.1, exit() here stopped the whole cron run.
        $logger->error('SFTP export not sent: login failed on @host.', ['@host' => $sftp_details['host']]);
        return FALSE;
      }
      // Directory without its trailing separators; "/" stays the root, an
      // empty destination is the login directory.
      $destination = (string) $sftp_details['destination'];
      $directory = rtrim($destination, '/\\');
      $remote = ($directory !== '' || str_starts_with($destination, '/')) ? $directory . '/' . $file_name : $file_name;
      return (bool) $sftp->put($remote, $source_path, $mode);
    }
    catch (\Throwable $e) {
      $logger->error('SFTP export not sent to @host: @message', [
        '@host' => $sftp_details['host'],
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
  }

  // phpcs:enable

}
