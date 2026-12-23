<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Source of ace for yaml_editor, shipped by the profile, and update 10405.
 *
 * The module yaml_editor installs editor_source ".../ace/1.2.0/ace.min.js".
 * Loaded from ace.min.js, ace does not find its base path and asks for
 * mode-yaml.js and theme-chrome.js next to the page (404): the YAML editor of
 * the dynamic field has neither highlighting nor theme. From ace.js, both
 * load.
 *
 * Redmine #73206.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class YamlEditorSourceTest extends KernelTestBase {

  /**
   * Default value of yaml_editor 8.x-1.3.
   */
  private const MODULE_DEFAULT = '//cdnjs.cloudflare.com/ajax/libs/ace/1.2.0/ace.min.js';

  /**
   * Value provided by the profile.
   */
  private const PROFILE_VALUE = '//cdnjs.cloudflare.com/ajax/libs/ace/1.2.0/ace.js';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The config of the profile overrides that of the module only when the
    // profile is the install profile, as on the sites.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installConfig(['system']);
    require_once dirname(__DIR__, 5) . '/vactory_starter_kit.install';
  }

  /**
   * Installing yaml_editor gives the source of the profile.
   */
  public function testInstallGivesAceJs(): void {
    $this->installYamlEditor();
    $config = $this->config('yaml_editor.config');
    $this->assertSame(self::PROFILE_VALUE, $config->get('editor_source'));
    $this->assertSame('ace/theme/chrome', $config->get('editor_theme'));
  }

  /**
   * Update 10405 replaces the default of the module, once.
   */
  public function testUpdateReplacesModuleDefault(): void {
    $this->installYamlEditor();
    $this->config('yaml_editor.config')->set('editor_source', self::MODULE_DEFAULT)->save();

    $this->assertStringContainsString('ace.js instead of ace.min.js', (string) vactory_starter_kit_update_10405());
    $this->assertSame(self::PROFILE_VALUE, $this->config('yaml_editor.config')->get('editor_source'));
    $this->assertSame('ace/theme/chrome', $this->config('yaml_editor.config')->get('editor_theme'));

    // Run again: nothing changes.
    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10405());
    $this->assertSame(self::PROFILE_VALUE, $this->config('yaml_editor.config')->get('editor_source'));
  }

  /**
   * Update 10405 keeps a source set by the site.
   */
  public function testUpdateKeepsSiteValue(): void {
    $this->installYamlEditor();
    $site_value = '/libraries/ace/src-min-noconflict/ace.js';
    $this->config('yaml_editor.config')->set('editor_source', $site_value)->save();

    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10405());
    $this->assertSame($site_value, $this->config('yaml_editor.config')->get('editor_source'));
  }

  /**
   * Without yaml_editor, update 10405 does nothing and creates no config.
   */
  public function testUpdateWithoutYamlEditor(): void {
    $this->assertStringContainsString('nothing to do', (string) vactory_starter_kit_update_10405());
    $this->assertTrue($this->config('yaml_editor.config')->isNew());
  }

  /**
   * Installs yaml_editor as a site does.
   */
  private function installYamlEditor(): void {
    $this->container->get('module_installer')->install(['yaml_editor']);
  }

}
