<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\File\FileSystem;

/**
 * File system of the tests: moves a test upload as PHP moves a real one.
 *
 * PHP's move_uploaded_file() only moves the files of a real HTTP upload. A
 * test request carries files created by the test.
 */
class UploadedFileTestFileSystem extends FileSystem {

  /**
   * {@inheritdoc}
   */
  public function moveUploadedFile($filename, $uri) {
    return rename($filename, $this->realpath($uri) ?: $uri);
  }

}
