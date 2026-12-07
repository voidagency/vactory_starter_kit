<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * Checks that the profile does not use the file_validate_* validators.
 *
 * The file_validate_*() functions and the matching #upload_validators keys
 * were removed in Drupal 11: an upload then throws PluginNotFoundException.
 * Since Drupal 10.2 the core constraints replace them (FileExtension,
 * FileSizeLimit, FileImageDimensions, FileIsImage, FileNameLength), and the
 * file.validator service replaces the direct calls.
 *
 * @group vactory_core
 */
class NoLegacyFileValidatorTest extends UnitTestCase {

  /**
   * Files that still use them, each with the change that fixes it.
   *
   * @var string[]
   */
  protected const KNOWN = [
    // Redmine #72243, PR #1086.
    'modules/vactory_seo_noindex/src/Form/SettingsForm.php',
  ];

  /**
   * No PHP file of the profile, outside the tests, uses file_validate.
   */
  public function testNoFileValidateInProfile(): void {
    $profile = dirname(__DIR__, 5);
    $found = [];
    $skipped = ['.git', 'vendor', 'node_modules', 'tests', 'fixtures'];
    $iterator = new \RecursiveIteratorIterator(
      new \RecursiveCallbackFilterIterator(
        new \RecursiveDirectoryIterator($profile, \FilesystemIterator::SKIP_DOTS),
        static fn (\SplFileInfo $file) => !$file->isDir() || !in_array($file->getFilename(), $skipped, TRUE)
      )
    );
    foreach ($iterator as $file) {
      if (!preg_match('/\.(php|module|inc|install|profile|theme)$/', $file->getFilename())) {
        continue;
      }
      $relative = substr($file->getPathname(), strlen($profile) + 1);
      if (in_array($relative, self::KNOWN, TRUE)) {
        continue;
      }
      foreach (file($file->getPathname()) as $number => $line) {
        if (str_contains($line, 'file_validate')) {
          $found[] = $relative . ':' . ($number + 1);
        }
      }
    }
    $this->assertSame([], $found, 'Replace file_validate_* with the core constraints (FileExtension, FileSizeLimit…) or the file.validator service.');
  }

}
