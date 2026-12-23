<?php

namespace Drupal\Tests\vactory_icon\Kernel;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\Core\Test\TestDatabase;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Icomoon archive is checked before extraction (Redmine #73021).
 *
 * The archive sent through the settings form of the Icomoon provider is run
 * through the submit handler of the provider, as the settings form does. Only
 * the files of an Icomoon font package are written to public://vactory_icon;
 * an archive with an unsafe path or an oversized file is refused and the
 * icons already in place are kept.
 *
 * @group vactory_icon
 */
#[RunTestsInSeparateProcesses]
class IcomoonArchiveExtractionTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'vactory_icon'];

  /**
   * Icomoon package shipped with the module, used as a legitimate archive.
   */
  private const PACKAGE = __DIR__ . '/../../../libraries/fontIconPicker/icomoon';

  /**
   * Last uploaded file id.
   *
   * @var int|string
   */
  private $fid;

  /**
   * {@inheritdoc}
   *
   * The real file system: ZipArchive cannot open a vfs:// archive, and the
   * provider reads the uploaded archive through its real path.
   */
  protected function setUpFilesystem() {
    $this->siteDirectory = (new TestDatabase($this->databasePrefix))->getTestSitePath();
    mkdir($this->siteDirectory . '/files/config/sync', 0775, TRUE);
    $this->setSetting('file_public_path', $this->siteDirectory . '/files');
    $this->setSetting('config_sync_directory', $this->siteDirectory . '/files/config/sync');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system']);
    $directory = 'public://vactory_icon';
    \Drupal::service('file_system')->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY);
  }

  /**
   * A legitimate Icomoon archive gives its icons; demo files are left out.
   */
  public function testLegitimateArchiveIsExtracted(): void {
    $this->submitArchive($this->packageEntries());

    $this->assertFileExists('public://vactory_icon/selection.json');
    $this->assertFileExists('public://vactory_icon/style.css');
    foreach (['eot', 'svg', 'ttf', 'woff'] as $extension) {
      $this->assertFileExists("public://vactory_icon/fonts/icomoon.$extension");
    }
    $this->assertFileDoesNotExist('public://vactory_icon/demo.html');
    $this->assertFileDoesNotExist('public://vactory_icon/demo-files');
    $this->assertFileDoesNotExist('public://vactory_icon/Read Me.txt');
    $this->assertNotEmpty($this->icons());
    $this->assertSame((int) $this->fid, (int) $this->config('vactory_icon.settings')->get('icomoon_fid'));
    // The SVG font keeps its glyphs and their metrics once sanitized.
    $source = file_get_contents(self::PACKAGE . '/fonts/icomoon.svg');
    $written = file_get_contents('public://vactory_icon/fonts/icomoon.svg');
    foreach (['<glyph ', 'horiz-adv-x=', 'units-per-em=', '<font-face ', '<missing-glyph '] as $needle) {
      $this->assertSame(substr_count($source, $needle), substr_count($written, $needle), $needle);
    }
  }

  /**
   * An SVG font is written sanitized: active content is removed.
   */
  public function testSvgFontIsSanitized(): void {
    $entries = $this->packageEntries();
    $entries['fonts/icomoon.svg'] = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/1999/xlink" onload="alert(1)">'
      . '<script>alert(2)</script><defs><font id="f" horiz-adv-x="512"><font-face units-per-em="512" ascent="480" descent="-32"/>'
      . '<glyph unicode="a" d="M0 0h512v512h-512z" onmouseover="alert(3)"/>'
      . '<a x:href="javascript:alert(4)"><text>x</text></a>'
      . '<foreignObject><iframe src="https://example.com"/></foreignObject>'
      . '<set attributeName="onmouseover" to="alert(5)"/></font></defs></svg>';
    $this->submitArchive($entries);

    $written = file_get_contents('public://vactory_icon/fonts/icomoon.svg');
    $this->assertStringContainsString('<glyph unicode="a" d="M0 0h512v512h-512z"', $written);
    $this->assertStringContainsString('horiz-adv-x="512"', $written);
    $this->assertStringContainsString('units-per-em="512"', $written);
    $removed = [
      'alert', 'script', 'onload', 'onmouseover', 'javascript', 'foreignObject',
      'iframe', 'example.com', '<set', '<a', '<text',
    ];
    foreach ($removed as $needle) {
      $this->assertStringNotContainsString($needle, $written);
    }
    $this->assertNotEmpty($this->icons());
  }

  /**
   * Files an Icomoon package does not have are not written.
   */
  public function testUnexpectedFilesAreNotExtracted(): void {
    $entries = $this->packageEntries() + [
      'shell.php' => '<?php echo "x";',
      'page.html' => '<script>alert(1)</script>',
      'liga.js' => 'alert(1);',
      '.htaccess' => 'Options +ExecCGI',
      'fonts/icomoon.php' => '<?php echo "x";',
      'fonts/extra.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
      'fonts/handler.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>',
      'fonts/link.svg' => '<svg xmlns="http://www.w3.org/2000/svg" xmlns:x="http://www.w3.org/1999/xlink"><a x:href="javascript&#58;alert(1)"><text>x</text></a></svg>',
      'fonts/animate.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><set attributeName="onmouseover" to="alert(1)"/></svg>',
      'fonts/entity.svg' => '<!DOCTYPE svg [<!ENTITY e "x">]><svg xmlns="http://www.w3.org/2000/svg"><metadata>&e;</metadata></svg>',
      'fonts/broken.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)',
      'fonts/entity-font.svg' => '<!DOCTYPE svg [<!ENTITY e "x">]><svg xmlns="http://www.w3.org/2000/svg"><defs><font><glyph unicode="&e;" d="M0 0h1z"/></font></defs></svg>',
      'fonts/broken-font.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><defs><font><glyph unicode="a" d="M0 0h1z"></font>',
      'fonts/other-root.svg' => '<html xmlns="http://www.w3.org/1999/xhtml"><defs><font><glyph unicode="a" d="M0 0h1z"/></font></defs></html>',
    ];
    $this->submitArchive($entries);

    foreach (array_diff_key($entries, $this->packageEntries()) as $name => $contents) {
      $this->assertFileDoesNotExist("public://vactory_icon/$name");
    }
    $this->assertFileExists('public://vactory_icon/fonts/icomoon.svg');
    $this->assertNotEmpty($this->icons());
  }

  /**
   * An archive with a path out of the folder is refused; icons are kept.
   */
  public function testUnsafePathRefusesArchive(): void {
    $this->submitArchive($this->packageEntries());
    $fid = $this->fid;

    $entries = $this->packageEntries();
    $entries['selection.json'] = '{"icons":[]}';
    $entries['../escape.css'] = 'body{}';
    $this->submitArchive($entries);

    $this->assertFileDoesNotExist('public://escape.css');
    $this->assertFileDoesNotExist('public://vactory_icon/escape.css');
    $this->assertNotEmpty($this->icons(), 'The icons in place are kept.');
    $this->assertSame((int) $fid, (int) $this->config('vactory_icon.settings')->get('icomoon_fid'));
  }

  /**
   * An archive with an oversized file is refused; icons are kept.
   */
  public function testOversizedFileRefusesArchive(): void {
    $this->submitArchive($this->packageEntries());

    $entries = $this->packageEntries();
    $entries['selection.json'] = '{"icons":[]}';
    $entries['fonts/icomoon.ttf'] = str_repeat("\0", 10 * 1024 * 1024 + 1);
    $this->submitArchive($entries);

    $this->assertLessThan(1024 * 1024, filesize('public://vactory_icon/fonts/icomoon.ttf'));
    $this->assertNotEmpty($this->icons(), 'The icons in place are kept.');
  }

  /**
   * A new archive replaces the fonts of the previous one.
   */
  public function testNewArchiveReplacesOldFonts(): void {
    $this->submitArchive($this->packageEntries());

    $entries = [];
    foreach ($this->packageEntries() as $name => $contents) {
      $entries[str_replace('fonts/icomoon.', 'fonts/renamed.', $name)] = $contents;
    }
    $this->submitArchive($entries);

    $this->assertFileExists('public://vactory_icon/fonts/renamed.woff');
    $this->assertFileDoesNotExist('public://vactory_icon/fonts/icomoon.woff');
    $this->assertSame((int) $this->fid, (int) $this->config('vactory_icon.settings')->get('icomoon_fid'));
  }

  /**
   * A write failure is reported; the config keeps the previous archive.
   */
  public function testWriteFailureKeepsPreviousArchive(): void {
    $this->submitArchive($this->packageEntries());
    $fid = $this->fid;
    // A file where the fonts folder is to be makes the write fail.
    \Drupal::service('file_system')->deleteRecursive('public://vactory_icon/fonts');
    file_put_contents('public://vactory_icon/fonts', '');

    $this->submitArchive($this->packageEntries());

    $this->assertNotEmpty(\Drupal::messenger()->messagesByType('error'));
    $this->assertSame((int) $fid, (int) $this->config('vactory_icon.settings')->get('icomoon_fid'));
    $this->assertNotEmpty($this->icons());
  }

  /**
   * Entries of the Icomoon package shipped with the module.
   */
  private function packageEntries(): array {
    $entries = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::PACKAGE, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      $name = substr($file->getPathname(), strlen(self::PACKAGE) + 1);
      $entries[$name] = file_get_contents($file->getPathname());
    }
    $this->assertArrayHasKey('selection.json', $entries);
    $this->assertArrayHasKey('demo.html', $entries);
    return $entries;
  }

  /**
   * Builds a zip, uploads it as a file and submits the provider settings.
   */
  private function submitArchive(array $entries): void {
    $path = $this->siteDirectory . '/upload-' . count(glob($this->siteDirectory . '/upload-*')) . '.zip';
    $zip = new \ZipArchive();
    $this->assertTrue($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE));
    foreach ($entries as $name => $contents) {
      $zip->addFromString($name, $contents);
    }
    $zip->close();

    $uri = 'public://vactory_icon/' . basename($path);
    copy($path, $uri);
    $file = File::create(['uri' => $uri]);
    $file->save();
    $this->fid = $file->id();

    $form_state = (new FormState())->setValues(['selection' => [$file->id()]]);
    $config = \Drupal::configFactory()->getEditable('vactory_icon.settings');
    $this->provider()->settingsFormSubmit($form_state, $config);
  }

  /**
   * The Icomoon provider plugin.
   */
  private function provider() {
    return \Drupal::service('plugin.manager.vactory_icon')->createInstance('icomoon_icon_provider');
  }

  /**
   * Icons listed by the provider.
   */
  private function icons(): array {
    $decoded = $this->provider()->fetchIcons($this->config('vactory_icon.settings'));
    return $decoded['icons'] ?? [];
  }

}
