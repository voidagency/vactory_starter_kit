<?php

namespace Drupal\Tests\vactory_webform_custom\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;

/**
 * Default extensions of the webform file elements (no html).
 *
 * @group vactory_webform_custom
 */
class WebformDefaultFileExtensionsTest extends KernelTestBase {

  /**
   * Webform's default list, current versions (6.x).
   */
  private const WEBFORM_DEFAULT = 'gif jpg jpeg png bmp eps tif pict psd txt rtf html odf pdf doc docx ppt pptx xls xlsx xml avi mov mp3 mp4 ogg wav bz2 dmg gz jar rar sit svg tar zip';

  /**
   * Webform's default list, older versions (no jpeg, no mp4).
   */
  private const WEBFORM_OLD_DEFAULT = 'gif jpg png bmp eps tif pict psd txt rtf html odf pdf doc docx ppt pptx xls xlsx xml avi mov mp3 ogg wav bz2 dmg gz jar rar sit svg tar zip';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path',
    'path_alias',
    'field',
    'file',
    'webform',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'webform']);
  }

  /**
   * Returns the default managed file extensions, as a list.
   */
  private function defaultExtensions(): array {
    return explode(' ', $this->config('webform.settings')->get('file.default_managed_file_extensions'));
  }

  /**
   * Installs vactory_webform_custom the way a site does.
   */
  private function installModule(): void {
    $this->container->get('module_installer')->install(['vactory_webform_custom']);
  }

  /**
   * Runs the update hook of the (installed) module.
   */
  private function runUpdate(): string {
    $this->container->get('module_handler')->loadInclude('vactory_webform_custom', 'install');
    return (string) vactory_webform_custom_update_10401();
  }

  /**
   * Installing the module removes html from webform's default extensions.
   *
   * The upload validators of a file element without #file_extensions (the
   * form and the decoupled upload resource read them) no longer accept html.
   */
  public function testInstallRemovesHtml(): void {
    $this->assertContains('html', $this->defaultExtensions(), 'Webform ships html.');
    $this->installModule();

    // The module's optional webform.settings is not applied (webform's
    // settings already exist): its file_public is TRUE, webform's FALSE.
    $this->assertFalse($this->config('webform.settings')->get('file.file_public'));
    $extensions = $this->defaultExtensions();
    $this->assertNotContains('html', $extensions);
    $this->assertSame(array_values(array_diff(explode(' ', self::WEBFORM_DEFAULT), ['html'])), $extensions);

    $webform = Webform::create([
      'id' => 'test_extensions',
      'title' => 'Extensions',
      'elements' => Yaml::encode([
        'attachment' => ['#type' => 'managed_file', '#title' => 'Attachment'],
        'csv' => [
          '#type' => 'managed_file',
          '#title' => 'CSV',
          '#file_extensions' => 'csv html',
        ],
      ]),
    ]);
    $webform->save();
    $submission = WebformSubmission::create(['webform_id' => $webform->id()]);
    $manager = $this->container->get('plugin.manager.webform.element');
    $validators = [];
    foreach (['attachment', 'csv'] as $key) {
      $element = $webform->getElement($key);
      $manager->createInstance('managed_file')->prepare($element, $submission);
      $validators[$key] = explode(' ', $element['#upload_validators']['FileExtension']['extensions']);
    }
    $this->assertNotContains('html', $validators['attachment']);
    $this->assertContains('pdf', $validators['attachment']);
    $this->assertContains('svg', $validators['attachment']);
    // Extensions set on the element are the site's choice: kept.
    $this->assertSame(['csv', 'html'], $validators['csv']);
  }

  /**
   * A site that syncs its config keeps the synced value.
   */
  public function testInstallWhileSyncingKeepsValue(): void {
    // Enabled without its install hook, which is then run as when syncing.
    $this->enableModules(['vactory_webform_custom']);
    $this->container->get('module_handler')->loadInclude('vactory_webform_custom', 'install');
    $this->container->get('config.installer')->setSyncing(TRUE);
    vactory_webform_custom_install(TRUE);
    $this->container->get('config.installer')->setSyncing(FALSE);
    $this->assertContains('html', $this->defaultExtensions());
  }

  /**
   * The update removes html from the lists webform shipped.
   *
   * @dataProvider shippedValues
   */
  public function testUpdateRemovesHtmlFromShippedValue(string $value): void {
    $this->installModule();
    $this->config('webform.settings')->set('file.default_managed_file_extensions', $value)->save();
    $message = $this->runUpdate();

    $this->assertSame(array_values(array_diff(explode(' ', $value), ['html'])), $this->defaultExtensions());
    $this->assertStringContainsString('html removed', $message);
  }

  /**
   * Lists shipped by webform (and by the profile) over the versions.
   */
  public static function shippedValues(): array {
    return [
      'webform 6' => [self::WEBFORM_DEFAULT],
      'older webform' => [self::WEBFORM_OLD_DEFAULT],
    ];
  }

  /**
   * A list the site changed is kept; the message says to check it.
   */
  public function testUpdateKeepsCustomValue(): void {
    $this->installModule();
    $this->config('webform.settings')->set('file.default_managed_file_extensions', 'pdf html')->save();
    $message = $this->runUpdate();

    $this->assertSame(['pdf', 'html'], $this->defaultExtensions());
    $this->assertStringContainsString('kept', $message);
  }

  /**
   * A list without html is not touched.
   */
  public function testUpdateWithoutHtmlDoesNothing(): void {
    $this->installModule();
    $this->config('webform.settings')->set('file.default_managed_file_extensions', 'pdf doc')->save();
    $this->assertSame('Nothing to do.', $this->runUpdate());
    $this->assertSame(['pdf', 'doc'], $this->defaultExtensions());
  }

  /**
   * The webform.settings shipped by the module does not allow html.
   */
  public function testShippedConfigHasNoHtml(): void {
    $path = $this->container->get('extension.list.module')->getPath('vactory_webform_custom');
    $shipped = Yaml::decode(file_get_contents($path . '/config/optional/webform.settings.yml'));
    $extensions = explode(' ', $shipped['file']['default_managed_file_extensions']);
    $this->assertNotContains('html', $extensions);
    $this->assertContains('pdf', $extensions);
  }

}
