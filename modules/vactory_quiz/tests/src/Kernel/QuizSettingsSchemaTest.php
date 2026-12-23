<?php

namespace Drupal\Tests\vactory_quiz\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\SchemaCheckTestTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The config shipped by vactory_quiz follows its schema (Redmine #73162).
 *
 * Until 3.4.1, vactory_quiz.settings was typed as a plain mapping (no _core
 * nor langcode, which config_translation needs) and shipped a
 * dependencies.enforced key, meaningless for simple config; the schema of the
 * quiz question widget described a "size" setting the widget does not have,
 * and not its answers_cardinality setting.
 *
 * @group vactory_quiz
 */
#[RunTestsInSeparateProcesses]
class QuizSettingsSchemaTest extends KernelTestBase {

  use SchemaCheckTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    // The modules of the widgets of the shipped quiz form display; only
    // their schemas are needed.
    $this->enableModules([
      'user',
      'field',
      'text',
      'node',
      'options',
      'datetime',
      'file',
      'image',
      'media',
      'views',
      'media_library',
      'path',
      'scheduler',
      'vactory_quiz',
    ]);
  }

  /**
   * Reads a config file shipped by the module.
   */
  protected function shipped(string $directory, string $name): array {
    $data = (new FileStorage(dirname(__DIR__, 3) . '/config/' . $directory))->read($name);
    $this->assertIsArray($data, "vactory_quiz ships $name.");
    return $data;
  }

  /**
   * The shipped settings are saved under the strict schema check.
   */
  public function testShippedSettingsFollowTheSchema(): void {
    $settings = $this->shipped('install', 'vactory_quiz.settings');
    // As the installer saves it.
    $settings['_core']['default_config_hash'] = 'test';
    $settings['langcode'] = 'fr';
    $this->config('vactory_quiz.settings')->setData($settings)->save();
    $this->assertSame('Valider', $this->config('vactory_quiz.settings')->get('validate_answer_title'));
  }

  /**
   * The shipped quiz form display follows the schema of its widgets.
   */
  public function testShippedFormDisplayFollowsTheSchema(): void {
    $name = 'core.entity_form_display.node.vactory_quiz.default';
    $display = $this->shipped('optional', $name);
    $this->assertSame(4, $display['content']['field_quiz_questions']['settings']['answers_cardinality']);
    $this->assertConfigSchema($this->container->get('config.typed'), $name, $display);
  }

}
