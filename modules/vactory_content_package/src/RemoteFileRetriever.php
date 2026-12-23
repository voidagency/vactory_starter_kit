<?php

namespace Drupal\vactory_content_package;

use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\file\FileInterface;
use GuzzleHttp\Exception\GuzzleException;

/**
 * Downloads a remote file into a managed file.
 *
 * Replaces system_retrieve_file(), removed from Drupal 11, for the way the
 * content package and page import use it: managed file, renamed when a file
 * with the same name exists, errors shown as messages and FALSE returned.
 *
 * @internal
 */
final class RemoteFileRetriever {

  /**
   * Downloads $url into $directory as a managed file.
   *
   * @param string $url
   *   Absolute URL of the file.
   * @param string $directory
   *   Destination directory (stream wrapper URI).
   *
   * @return \Drupal\file\FileInterface|false
   *   The file entity, or FALSE when it could not be fetched or saved.
   */
  public static function retrieve(string $url, string $directory): FileInterface|false {
    $file_system = \Drupal::service('file_system');
    $parsed_url = parse_url($url);
    $path = $directory;
    if (is_dir($file_system->realpath($directory))) {
      // Prevent URIs with triple slashes when glueing parts together.
      $path = str_replace('///', '//', "$directory/") . $file_system->basename($parsed_url['path'] ?? '');
    }
    try {
      $data = (string) \Drupal::httpClient()->get($url)->getBody();
      $file = \Drupal::service('file.repository')->writeData($data, $path, FileExists::Rename);
    }
    catch (GuzzleException $exception) {
      \Drupal::messenger()->addError(t('Failed to fetch file due to error "%error"', ['%error' => $exception->getMessage()]));
      return FALSE;
    }
    catch (FileException | \InvalidArgumentException $e) {
      \Drupal::messenger()->addError(t('Failed to save file due to error "%error"', ['%error' => $e->getMessage()]));
      return FALSE;
    }
    return $file;
  }

}
