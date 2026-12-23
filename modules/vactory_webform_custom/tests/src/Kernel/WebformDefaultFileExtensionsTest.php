<?php

namespace Drupal\Tests\vactory_webform_custom\Kernel;

use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\webform\Entity\Webform;
use Drupal\webform\Entity\WebformSubmission;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Default extensions of the webform file elements: the profile's short list.
 *
 * @group vactory_webform_custom
 */
#[RunTestsInSeparateProcesses]
class WebformDefaultFileExtensionsTest extends KernelTestBase {

  /**
   * The profile's list (Redmine #73022).
   */
  private const PROFILE_LIST = 'gif jpg jpeg png webp svg pdf txt rtf odt ods odp doc docx xls xlsx ppt pptx csv mp3 mp4 mov';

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
    // The modules of the profile are only discovered when the profile is the
    // install profile, as on the sites of the projects.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('path_alias');
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('webform', ['webform']);
    $this->installConfig(['system', 'webform']);
  }

  /**
   * Returns the default managed file extensions.
   */
  private function defaultExtensions(): string {
    return $this->config('webform.settings')->get('file.default_managed_file_extensions');
  }

  /**
   * Installs vactory_webform_custom the way a site does.
   */
  private function installModule(): void {
    $this->container->get('module_installer')->install(['vactory_webform_custom']);
  }

  /**
   * Runs update 10401 as drush updb does, the module being at 10400.
   */
  private function runUpdate(): string {
    $registry = $this->container->get('update.update_hook_registry');
    $registry->setInstalledVersion('vactory_webform_custom', 10400);
    require_once $this->root . '/core/includes/update.inc';
    // As drush updb, which loads the .install files of the enabled modules
    // (drupal_load_updates()) before listing the updates.
    \Drupal::moduleHandler()->loadInclude('vactory_webform_custom', 'install');
    $pending = update_get_update_list()['vactory_webform_custom']['pending'] ?? [];
    $this->assertArrayHasKey(10401, $pending, 'Update 10401 of vactory_webform_custom is not pending.');

    // As the batch of drush updb: finished unless the update says otherwise.
    $context = ['sandbox' => [], 'finished' => 1];
    update_do_one('vactory_webform_custom', 10401, [], $context);
    $results = $context['results']['vactory_webform_custom'][10401] ?? [];
    $this->assertTrue($results['results']['success'] ?? FALSE, 'Update 10401 failed.');
    $this->assertSame(10401, (int) $registry->getInstalledVersion('vactory_webform_custom'));
    return (string) $results['results']['query'];
  }

  /**
   * Validates a file name against an element's upload validators.
   *
   * Prepares the element as the form and the decoupled upload resource do,
   * then runs the file validator of the core on an unsaved file.
   *
   * @return bool
   *   TRUE if the file is accepted.
   */
  private function accepts(Webform $webform, string $key, string $filename): bool {
    $element = $webform->getElement($key);
    $submission = WebformSubmission::create(['webform_id' => $webform->id()]);
    $this->container->get('plugin.manager.webform.element')
      ->createInstance('managed_file')
      ->prepare($element, $submission);
    $file = File::create(['uri' => 'public://' . $filename, 'filename' => $filename]);
    $violations = $this->container->get('file.validator')->validate($file, $element['#upload_validators']);
    return count($violations) === 0;
  }

  /**
   * Installing the module sets the profile list; uploads are checked by it.
   */
  public function testInstallSetsProfileList(): void {
    $this->assertSame(self::WEBFORM_DEFAULT, $this->defaultExtensions(), 'Webform ships its own list.');
    $this->installModule();

    // The module's optional webform.settings is not applied (webform's
    // settings already exist): its file_public is TRUE, webform's FALSE.
    $this->assertFalse($this->config('webform.settings')->get('file.file_public'));
    $this->assertSame(self::PROFILE_LIST, $this->defaultExtensions());

    $webform = Webform::create([
      'id' => 'test_extensions',
      'title' => 'Extensions',
      'elements' => Yaml::encode([
        'attachment' => ['#type' => 'managed_file', '#title' => 'Attachment'],
        'archive' => [
          '#type' => 'managed_file',
          '#title' => 'Archive',
          '#file_extensions' => 'zip jar',
        ],
      ]),
    ]);
    $webform->save();

    // Element without extensions of its own: the default list.
    $this->assertFalse($this->accepts($webform, 'attachment', 'tool.jar'));
    $this->assertFalse($this->accepts($webform, 'attachment', 'page.html'));
    $this->assertFalse($this->accepts($webform, 'attachment', 'files.zip'));
    $this->assertTrue($this->accepts($webform, 'attachment', 'cv.pdf'));
    $this->assertTrue($this->accepts($webform, 'attachment', 'logo.svg'));
    // Extensions set on the element are the form's choice: kept.
    $this->assertTrue($this->accepts($webform, 'archive', 'files.zip'));
    $this->assertTrue($this->accepts($webform, 'archive', 'tool.jar'));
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
    $this->assertSame(self::WEBFORM_DEFAULT, $this->defaultExtensions());
  }

  /**
   * The update replaces exactly the lists webform shipped.
   *
   * @dataProvider shippedValues
   */
  public function testUpdateReplacesShippedValue(string $value): void {
    $this->installModule();
    $this->config('webform.settings')->set('file.default_managed_file_extensions', $value)->save();
    $message = $this->runUpdate();

    $this->assertSame(self::PROFILE_LIST, $this->defaultExtensions());
    $this->assertStringContainsString('replaced by the profile list', $message);
  }

  /**
   * Lists shipped by webform over the versions, with or without html.
   */
  public static function shippedValues(): array {
    $without_html = fn(string $list) => implode(' ', array_diff(explode(' ', $list), ['html']));
    return [
      'webform 6' => [self::WEBFORM_DEFAULT],
      'older webform' => [self::WEBFORM_OLD_DEFAULT],
      'webform 6 without html' => [$without_html(self::WEBFORM_DEFAULT)],
      'older webform without html' => [$without_html(self::WEBFORM_OLD_DEFAULT)],
    ];
  }

  /**
   * A list the site changed is kept; the message says so.
   *
   * @dataProvider customValues
   */
  public function testUpdateKeepsCustomValue(string $value): void {
    $this->installModule();
    $this->config('webform.settings')->set('file.default_managed_file_extensions', $value)->save();
    $message = $this->runUpdate();

    $this->assertSame($value, $this->defaultExtensions());
    $this->assertStringContainsString('changed on this site; kept', $message);
  }

  /**
   * Lists a site may have set.
   */
  public static function customValues(): array {
    return [
      'short list with html' => ['pdf html'],
      'webform list plus an extension' => [self::WEBFORM_DEFAULT . ' 7z'],
      'short list' => ['pdf doc'],
    ];
  }

  /**
   * A site already on the profile list: nothing to do.
   */
  public function testUpdateOnProfileListDoesNothing(): void {
    $this->installModule();
    $this->assertSame('Nothing to do.', $this->runUpdate());
    $this->assertSame(self::PROFILE_LIST, $this->defaultExtensions());
  }

  /**
   * The webform.settings shipped by the module has the profile list.
   */
  public function testShippedConfigHasProfileList(): void {
    $path = $this->container->get('extension.list.module')->getPath('vactory_webform_custom');
    $shipped = Yaml::decode(file_get_contents($path . '/config/optional/webform.settings.yml'));
    $this->assertSame(self::PROFILE_LIST, $shipped['file']['default_managed_file_extensions']);
  }

}
