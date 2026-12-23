<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\Core\Site\Settings;
use Drupal\file\Entity\File;
use Drupal\file\Upload\InputStreamUploadedFile;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Every uploaded SVG file is sanitized.
 *
 * Checked through the paths that run in production: the core upload handler
 * with the validators of an SVG upload field (as the image fields of the
 * dynamic field and the locator settings do) and the form of a webform
 * rendered by Drupal (managed_file, SVG allowed by default).
 *
 * Redmine #72254.
 *
 * @group vactory_core
 */
class SvgSanitizeUploadTest extends ExistingSiteBase {

  /**
   * Message of a refused SVG.
   */
  const MESSAGE = 'cannot be read as a valid SVG image';

  /**
   * Markers of active content, none of them may remain after the upload.
   */
  const ACTIVE = [
    '<script',
    'alert(',
    'onload',
    'onclick',
    'javascript:',
    'foreignObject',
    'https://example.com',
  ];

  /**
   * Files written by the test outside file entities.
   *
   * @var string[]
   */
  protected array $paths = [];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->paths as $path) {
      @unlink($path);
    }
    parent::tearDown();
  }

  /**
   * Upload handler: active content is removed, the drawing is kept.
   */
  public function testUploadRemovesActiveContent(): void {
    $result = $this->upload('logo.svg', $this->trappedSvg());
    $this->assertCount(0, $result->getViolations());
    $file = $result->getFile();
    $this->markEntityForCleanup($file);
    $body = file_get_contents($file->getFileUri());
    foreach (self::ACTIVE as $marker) {
      $this->assertStringNotContainsStringIgnoringCase($marker, $body);
    }
    $this->assertStringContainsString('<circle', $body);
    $this->assertStringContainsString('<rect', $body);
    $this->assertSame(strlen($body), (int) File::load($file->id())->getSize(), 'The saved size is the size of the sanitized file.');
  }

  /**
   * Upload handler: legitimate logos and icons are accepted, drawing intact.
   */
  public function testUploadAcceptsLegitimateSvg(): void {
    foreach ($this->legitimateSvgs() as $filename => [$body, $markers]) {
      $result = $this->upload($filename, $body);
      $this->assertCount(0, $result->getViolations(), $filename);
      $file = $result->getFile();
      $this->markEntityForCleanup($file);
      $saved = file_get_contents($file->getFileUri());
      foreach ($markers as $marker) {
        $this->assertStringContainsString($marker, $saved, $filename);
      }
    }
  }

  /**
   * Upload handler: an SVG that cannot be parsed is refused.
   */
  public function testUploadRefusesUnreadableSvg(): void {
    $count = $this->countFiles();
    $result = $this->upload('broken.svg', '<svg xmlns="http://www.w3.org/2000/svg"><g><circle r="4"/></svg>');
    $this->assertCount(1, $result->getViolations());
    $this->assertStringContainsString(self::MESSAGE, (string) $result->getViolations()->get(0)->getMessage());
    $this->assertSame($count, $this->countFiles(), 'No file entity is saved.');
  }

  /**
   * Other files are not touched.
   */
  public function testOtherFilesAreNotTouched(): void {
    $body = "Notes: onload=\"alert(1)\" javascript:void(0)\n";
    $result = $this->upload('notes.txt', $body, 'txt');
    $this->assertCount(0, $result->getViolations());
    $this->markEntityForCleanup($result->getFile());
    $this->assertSame($body, file_get_contents($result->getFile()->getFileUri()));
  }

  /**
   * The sanitization is off with $settings['vactory_core_svg_sanitize'].
   */
  public function testSettingDisablesTheSanitization(): void {
    $settings = Settings::getAll();
    new Settings(['vactory_core_svg_sanitize' => FALSE] + $settings);
    try {
      $result = $this->upload('logo.svg', $this->trappedSvg());
    }
    finally {
      new Settings($settings);
    }
    $this->assertCount(0, $result->getViolations());
    $this->markEntityForCleanup($result->getFile());
    $this->assertSame($this->trappedSvg(), file_get_contents($result->getFile()->getFileUri()));
  }

  /**
   * Webform rendered by Drupal, managed_file element.
   */
  public function testWebformManagedFile(): void {
    $webform = Webform::create([
      'id' => 'test_svg_' . strtolower($this->randomMachineName(8)),
      'title' => 'SVG test',
      'elements' => Yaml::encode([
        'attachment' => [
          '#type' => 'managed_file',
          '#title' => 'Attachment',
          '#file_extensions' => 'png svg',
        ],
      ]),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);

    $this->drupalGet('/webform/' . $webform->id());
    $this->submitForm(['files[attachment]' => $this->localFile('logo.svg', $this->trappedSvg())], 'Submit');
    $this->assertSession()->pageTextNotContains(self::MESSAGE);

    \Drupal::entityTypeManager()->getStorage('webform_submission')->resetCache();
    $submissions = WebformSubmission::loadMultiple(\Drupal::entityQuery('webform_submission')
      ->accessCheck(FALSE)->condition('webform_id', $webform->id())->execute());
    $this->assertCount(1, $submissions);
    $submission = reset($submissions);
    $this->markEntityForCleanup($submission);
    $file = File::load($submission->getElementData('attachment'));
    $this->assertNotNull($file);
    $this->markEntityForCleanup($file);
    $body = file_get_contents($file->getFileUri());
    foreach (self::ACTIVE as $marker) {
      $this->assertStringNotContainsStringIgnoringCase($marker, $body);
    }
    $this->assertStringContainsString('<circle', $body);
  }

  /**
   * Uploads a file through the core upload handler, as a field widget does.
   */
  protected function upload(string $filename, string $body, string $extensions = 'svg') {
    $path = $this->localFile($filename, $body);
    $uploaded = new InputStreamUploadedFile($filename, $filename, $path, filesize($path));
    $destination = 'public://vactory-core-test';
    \Drupal::service('file_system')->prepareDirectory($destination, FileSystemInterface::CREATE_DIRECTORY);
    // $throw = FALSE (Drupal 10.3+): violations in the result, as the REST
    // resource does.
    return \Drupal::service('file.upload_handler')->handleFileUpload($uploaded, ['FileExtension' => ['extensions' => $extensions]], $destination, FileExists::Rename, FALSE);
  }

  /**
   * Writes a local file, removed in tearDown().
   */
  protected function localFile(string $filename, string $body): string {
    $dir = sys_get_temp_dir() . '/vactory_core_svg_test_' . getmypid();
    if (!is_dir($dir)) {
      mkdir($dir);
    }
    $path = $dir . '/' . $this->randomMachineName(6) . '-' . $filename;
    file_put_contents($path, $body);
    $this->paths[] = $path;
    return $path;
  }

  /**
   * Number of file entities.
   */
  protected function countFiles(): int {
    return (int) \Drupal::entityQuery('file')->accessCheck(FALSE)->count()->execute();
  }

  /**
   * An SVG drawing with active content.
   */
  protected function trappedSvg(): string {
    return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
      . '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="20" height="20" onload="alert(1)">'
      . '<script>alert(2)</script>'
      . '<circle cx="10" cy="10" r="5" fill="#c00" onclick="alert(3)"/>'
      . '<a xlink:href="javascript:alert(4)"><rect width="4" height="4"/></a>'
      . '<foreignObject width="10" height="10"><body xmlns="http://www.w3.org/1999/xhtml"><iframe src="javascript:alert(5)"></iframe></body></foreignObject>'
      . '<image href="https://example.com/pixel.png" width="1" height="1"/>'
      . '</svg>';
  }

  /**
   * Legitimate SVG files and the markup each must keep.
   *
   * @return array
   *   [body, markers] keyed by file name.
   */
  protected function legitimateSvgs(): array {
    return [
      'icon.svg' => [
        '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><path d="M12 2L2 22h20z" fill="currentColor"/></svg>',
        ['viewBox="0 0 24 24"', 'd="M12 2L2 22h20z"'],
      ],
      'logo.svg' => [
        '<?xml version="1.0" encoding="utf-8"?>' . "\n"
        . '<!-- Generator: Adobe Illustrator 22.1.0, SVG Export Plug-In . SVG Version: 6.00 Build 0)  -->' . "\n"
        . '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">' . "\n"
        . '<svg version="1.1" id="Logo" xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" x="0px" y="0px" viewBox="0 0 120 40" xml:space="preserve">'
        . '<style type="text/css">.st0{fill:url(#grad);}</style>'
        . '<defs><linearGradient id="grad" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#036"/><stop offset="1" stop-color="#09c"/></linearGradient></defs>'
        . '<g><rect class="st0" width="40" height="40"/><use xlink:href="#mark" x="50"/>'
        . '<path id="mark" d="M0 0h20v20H0z"/><text x="70" y="25" font-family="Arial">Logo</text></g>'
        . '</svg>',
        ['linearGradient', '.st0{fill:url(#grad);}', 'href="#mark"', '<text', 'viewBox="0 0 120 40"'],
      ],
    ];
  }

}
