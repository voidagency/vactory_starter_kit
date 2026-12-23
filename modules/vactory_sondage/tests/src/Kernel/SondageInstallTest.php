<?php

namespace Drupal\Tests\vactory_sondage\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_sondage\Services\SondageManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Installing vactory_sondage creates its body field.
 *
 * Drupal 11 core no longer ships field.storage.block_content.body (Drupal 10
 * ships it with block_content): the module ships the storage, the body field
 * and the displays that use it in config/optional (Redmine #72201).
 *
 * @group vactory_sondage
 */
#[RunTestsInSeparateProcesses]
class SondageInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'options',
    'datetime',
    'file',
    'image',
    'media',
    'views',
    'media_library',
    'menu_ui',
    'node',
    'path',
    'path_alias',
    'language',
    'content_translation',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'jsonapi_defaults',
    'block_content',
    'vactory_sms_sender',
    'vactory_reminder',
  ];

  /**
   * {@inheritdoc}
   *
   * Written by hook_install() of vactory_sondage; vactory_reminder declares
   * no schema for it.
   */
  protected static $configSchemaCheckerExclusions = [
    'vactory_reminder.settings',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The sondage formatter of the displays gets the sondage manager, whose
    // arguments (a service of vactory_decoupled, not installed here) are not
    // needed to save a display.
    $container->register('vactory_sondage.manager', SondageManager::class)
      ->setFactory([static::class, 'createSondageManager']);
  }

  /**
   * Returns a sondage manager without its services.
   *
   * @return \Drupal\vactory_sondage\Services\SondageManager
   *   The sondage manager.
   */
  public static function createSondageManager(): SondageManager {
    return (new \ReflectionClass(SondageManager::class))->newInstanceWithoutConstructor();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('block_content');
    // The dependencies are installed before vactory_sondage, with their
    // config: in Drupal 10 that of block_content has the body storage.
    $this->installConfig(['system', 'field', 'filter', 'text', 'language', 'block_content']);
  }

  /**
   * The module installs, with the body storage of the installed core.
   */
  public function testInstallCreatesBodyField(): void {
    $this->installSondage();
    $this->assertBodyField();
  }

  /**
   * An existing body storage is kept, as on a site where it already exists.
   */
  public function testInstallKeepsExistingBodyStorage(): void {
    if (!FieldStorageConfig::loadByName('block_content', 'body')) {
      $path = $this->container->get('extension.list.module')->getPath('vactory_sondage');
      $record = Yaml::decode(file_get_contents($path . '/config/optional/field.storage.block_content.body.yml'));
      $this->container->get('entity_type.manager')->getStorage('field_storage_config')
        ->createFromStorageRecord($record)
        ->save();
    }
    $uuid = FieldStorageConfig::loadByName('block_content', 'body')->uuid();

    $this->installSondage();

    $this->assertSame($uuid, FieldStorageConfig::loadByName('block_content', 'body')->uuid());
    $this->assertBodyField();
  }

  /**
   * Installs vactory_sondage, as the module installer does in an install.
   */
  private function installSondage(): void {
    $this->container->get('module_installer')->install(['vactory_sondage'], FALSE);
  }

  /**
   * Asserts the body field of the sondage block type and its displays.
   */
  private function assertBodyField(): void {
    $field = FieldConfig::loadByName('block_content', 'vactory_sondage', 'body');
    $this->assertNotNull($field, 'The body field of the sondage block type exists.');
    $this->assertSame('text_with_summary', $field->getType());
    $this->assertSame('Description', $field->getLabel());
    $form = EntityFormDisplay::load('block_content.vactory_sondage.default');
    $this->assertNotNull($form);
    $this->assertNotNull($form->getComponent('body'));
    $view = EntityViewDisplay::load('block_content.vactory_sondage.default');
    $this->assertNotNull($view);
    $this->assertNotNull($view->getComponent('body'));
  }

}
