<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\editor\Entity\Editor;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The text editors shipped by the profile are saved as on a new site.
 *
 * Drupal 11 no longer converts the old List plugin settings (reversed and
 * startIndex next to each other) on save: saving such an editor stopped the
 * installation with a TypeError (Redmine #72201).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ShippedEditorsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'image',
    'filter',
    'editor',
    'ckeditor5',
    'media',
    'linkit',
    'editor_advanced_link',
  ];

  /**
   * Each shipped editor is created from its file, as the config installer does.
   *
   * @dataProvider providerEditors
   */
  public function testShippedEditorIsSaved(string $format, bool $reversed): void {
    $this->createFromShippedFile('filter_format', 'filter.format.' . $format);
    $this->createFromShippedFile('editor', 'editor.editor.' . $format);

    $list = Editor::load($format)->getSettings()['plugins']['ckeditor5_list'];
    $this->assertSame($reversed, $list['properties']['reversed']);
    $this->assertTrue($list['properties']['startIndex']);
    $this->assertTrue($list['multiBlock']);
  }

  /**
   * Data provider: shipped text format, expected "reversed" setting.
   */
  public static function providerEditors(): array {
    return [
      'basic_html' => ['basic_html', FALSE],
      'full_html' => ['full_html', TRUE],
    ];
  }

  /**
   * Creates and saves a config entity from a file of the profile.
   */
  private function createFromShippedFile(string $entity_type, string $name): void {
    $path = $this->container->get('extension.list.profile')->getPath('vactory_starter_kit');
    $record = Yaml::decode(file_get_contents($path . '/config/install/' . $name . '.yml'));
    $this->container->get('entity_type.manager')->getStorage($entity_type)
      ->createFromStorageRecord($record)
      ->save();
  }

}
