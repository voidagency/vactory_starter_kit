<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_core\Drush\Commands\SvgSanitizeCommands;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Drush vactory:svg-sanitize: SVG files saved before the upload sanitization.
 *
 * Files are written to disk and saved as file entities without going through
 * the upload (as on a site before the update), then the command is run as
 * Drush builds it (create() with the container): first without --apply, then
 * with it (Redmine #72254).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class SvgSanitizeCommandsTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'file'];

  /**
   * A drawing with nothing to remove.
   */
  private const CLEAN = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><circle cx="5" cy="5" r="4"/></svg>';

  /**
   * A drawing with active content.
   */
  private const TRAPPED = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10" onload="alert(1)"><script>alert(2)</script><circle cx="5" cy="5" r="4"/></svg>';

  /**
   * Not an SVG.
   */
  private const BROKEN = '<svg xmlns="http://www.w3.org/2000/svg"><circle';

  /**
   * File name => fid.
   *
   * @var int[]
   */
  private array $fids = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // Copies of the originals in the folder of this test only.
    $this->setSetting('file_temp_path', $this->siteDirectory . '/temp');
    mkdir($this->siteDirectory . '/temp');
    $this->enableWithDeclaredDependencies('vactory_core');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $svgs = [
      'clean.svg' => self::CLEAN,
      'trapped.svg' => self::TRAPPED,
      'broken.svg' => self::BROKEN,
      'missing.svg' => NULL,
    ];
    foreach ($svgs as $name => $content) {
      $this->fids[$name] = $this->savedFile($name, $content);
    }
    // A file with another extension but the SVG MIME type is checked too.
    $this->fids['trapped.bin'] = $this->savedFile('trapped.bin', self::TRAPPED, 'image/svg+xml');
    // Not an SVG: never read.
    $this->fids['photo.png'] = $this->savedFile('photo.png', 'not an image', 'image/png');
  }

  /**
   * Without --apply: listed, nothing written.
   */
  public function testDryRunWritesNothing(): void {
    $rows = $this->runCommand([]);
    $this->assertSame([
      $this->fids['trapped.svg'] => SvgSanitizeCommands::SANITIZE,
      $this->fids['broken.svg'] => SvgSanitizeCommands::UNREADABLE,
      $this->fids['missing.svg'] => SvgSanitizeCommands::UNREADABLE,
      $this->fids['trapped.bin'] => SvgSanitizeCommands::SANITIZE,
    ], array_column($rows, 'status', 'fid'), 'The clean SVG and the PNG are not listed.');
    $trapped = $this->rowOf($rows, 'trapped.svg');
    $this->assertSame('public://trapped.svg', $trapped['uri']);
    $this->assertStringContainsString("Suspicious tag 'script'", $trapped['removed']);
    $this->assertStringContainsString("Suspicious attribute 'onload'", $trapped['removed']);
    $this->assertSame('', $trapped['backup']);
    $this->assertSame(self::TRAPPED, file_get_contents('public://trapped.svg'));
    $this->assertSame(strlen(self::TRAPPED), (int) File::load($this->fids['trapped.svg'])->getSize());
    $this->assertSame(self::CLEAN, file_get_contents('public://clean.svg'));
    $this->assertDirectoryDoesNotExist(SvgSanitizeCommands::BACKUP_DIR);
  }

  /**
   * With --apply: sanitized in place, original copied, unreadable left as is.
   */
  public function testApplySanitizes(): void {
    $rows = $this->runCommand(['apply' => TRUE]);
    $trapped = $this->rowOf($rows, 'trapped.svg');
    $this->assertSame(SvgSanitizeCommands::SANITIZE, $trapped['status']);

    $file = File::load($this->fids['trapped.svg']);
    $this->assertSame('public://trapped.svg', $file->getFileUri(), 'Same fid, same URI.');
    $body = file_get_contents('public://trapped.svg');
    foreach (['<script', 'alert(', 'onload'] as $marker) {
      $this->assertStringNotContainsString($marker, $body);
    }
    $this->assertStringContainsString('<circle', $body);
    $this->assertSame(strlen($body), (int) $file->getSize(), 'The saved size is the size of the sanitized file.');

    $this->assertStringStartsWith(SvgSanitizeCommands::BACKUP_DIR . '/', $trapped['backup']);
    $this->assertSame(self::TRAPPED, file_get_contents($trapped['backup']), 'The original is copied before it is rewritten.');

    $this->assertSame(self::CLEAN, file_get_contents('public://clean.svg'), 'Nothing to remove: not rewritten.');
    $this->assertSame(self::BROKEN, file_get_contents('public://broken.svg'), 'Unreadable: left as is.');
    $this->assertSame(SvgSanitizeCommands::UNREADABLE, $this->rowOf($rows, 'broken.svg')['status']);

    $again = array_column($this->runCommand([]), 'status', 'fid');
    $this->assertNotContains(SvgSanitizeCommands::SANITIZE, $again, 'A second run finds nothing more to sanitize.');
  }

  /**
   * Options --fid, --limit and --backup-dir=none.
   */
  public function testOptions(): void {
    $rows = $this->runCommand(['fid' => (string) $this->fids['broken.svg'] . ',' . $this->fids['clean.svg']]);
    $this->assertSame([$this->fids['broken.svg']], array_column($rows, 'fid'));

    $rows = $this->runCommand(['limit' => 2]);
    $this->assertSame([$this->fids['trapped.svg']], array_column($rows, 'fid'), 'Only the first two SVG files are checked.');

    $rows = $this->runCommand(['fid' => (string) $this->fids['trapped.svg'], 'apply' => TRUE, 'backup-dir' => 'none']);
    $this->assertSame('', $rows[0]['backup']);
    $this->assertStringNotContainsString('<script', file_get_contents('public://trapped.svg'));
    $this->assertDirectoryDoesNotExist(SvgSanitizeCommands::BACKUP_DIR);
  }

  /**
   * With --apply: a copy or a write that fails leaves the file as is.
   */
  public function testApplyErrorsLeaveTheFile(): void {
    $fid = (string) $this->fids['trapped.svg'];
    // The backup folder cannot be created: a file is in the way.
    file_put_contents($this->siteDirectory . '/temp/blocked', '');
    $blocked = $this->siteDirectory . '/temp/blocked/sub';
    $rows = $this->runCommand(['fid' => $fid, 'apply' => TRUE, 'backup-dir' => $blocked]);
    $this->assertSame(SvgSanitizeCommands::ERROR, $rows[0]['status']);
    $this->assertSame(self::TRAPPED, file_get_contents('public://trapped.svg'), 'No copy: not rewritten.');

    // The file cannot be written (except by root, which ignores the mode).
    if (function_exists('posix_getuid') && posix_getuid() === 0) {
      return;
    }
    chmod('public://trapped.svg', 0444);
    $rows = $this->runCommand(['fid' => $fid, 'apply' => TRUE, 'backup-dir' => 'none']);
    chmod('public://trapped.svg', 0644);
    $this->assertSame(SvgSanitizeCommands::ERROR, $rows[0]['status']);
    $this->assertSame(self::TRAPPED, file_get_contents('public://trapped.svg'));
    $this->assertSame(strlen(self::TRAPPED), (int) File::load($this->fids['trapped.svg'])->getSize(), 'Size not changed.');
  }

  /**
   * The upload validation still sanitizes, through the shared service.
   */
  public function testUploadValidationUsesTheSameSanitizer(): void {
    file_put_contents('public://new.svg', self::TRAPPED);
    $file = File::create(['uri' => 'public://new.svg', 'filename' => 'new.svg', 'filemime' => 'image/svg+xml']);
    $violations = $this->container->get('file.validator')->validate($file, []);
    $this->assertCount(0, $violations);
    $body = file_get_contents('public://new.svg');
    $this->assertStringNotContainsString('<script', $body);
    $this->assertStringContainsString('<circle', $body);
    $this->assertSame(strlen($body), (int) $file->getSize());
  }

  /**
   * Runs the command as Drush builds it.
   *
   * @param array $options
   *   Options given on the command line.
   *
   * @return array[]
   *   The rows.
   */
  private function runCommand(array $options): array {
    $command = SvgSanitizeCommands::create($this->container);
    return $command->svgSanitize($options + [
      'apply' => FALSE,
      'fid' => NULL,
      'limit' => 0,
      'backup-dir' => SvgSanitizeCommands::BACKUP_DIR,
      'format' => 'table',
    ])->getArrayCopy();
  }

  /**
   * Returns the row of a file.
   */
  private function rowOf(array $rows, string $name): array {
    foreach ($rows as $row) {
      if ((int) $row['fid'] === $this->fids[$name]) {
        return $row;
      }
    }
    $this->fail("No row for $name.");
  }

  /**
   * Writes a file (unless $content is NULL) and saves its entity.
   */
  private function savedFile(string $name, ?string $content, string $mime = 'image/svg+xml'): int {
    $uri = 'public://' . $name;
    if ($content !== NULL) {
      file_put_contents($uri, $content);
    }
    $file = File::create([
      'uri' => $uri,
      'filename' => $name,
      'filemime' => $mime,
      'filesize' => strlen($content ?? ''),
      'status' => 1,
    ]);
    $file->save();
    return (int) $file->id();
  }

}
