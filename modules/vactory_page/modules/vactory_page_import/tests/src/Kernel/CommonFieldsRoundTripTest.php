<?php

namespace Drupal\Tests\vactory_page_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The common fields of a template that is not multiple survive the export.
 *
 * Until 3.4.1 (Redmine #73169), the export wrote only the component of such a
 * template (widget_data[0]), not its common fields (widget_data[extra_field]),
 * and the import read every <field>|<type> column into the component: the
 * common fields were lost by an export then an import of the page.
 *
 * @group vactory_page_import
 */
#[RunTestsInSeparateProcesses]
class CommonFieldsRoundTripTest extends KernelTestBase {

  /**
   * The template: not multiple, with common fields and a common group.
   */
  const WIDGET_ID = 'vactory_dynamic_field_volatile:page_import_common';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_dynamic_field',
    'vactory_dynamic_field_volatile',
    'vactory_page_import',
  ];

  /**
   * Private files directory, on disk.
   */
  protected string $privateDirectory = '';

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    $this->privateDirectory = sys_get_temp_dir() . '/vactory_page_import_common_' . bin2hex(random_bytes(6));
    $this->setSetting('file_private_path', $this->privateDirectory);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $directory = $this->privateDirectory . '/volatile-df/page_import_common';
    mkdir($directory, 0775, TRUE);
    file_put_contents($directory . '/settings.yml', <<<YAML
name: 'Page import common fields'
multiple: FALSE
category: 'Test'
enabled: TRUE
fields:
  title:
    type: text
    label: 'Title'
  group_media:
    g_title: 'Media'
    caption:
      type: text
      label: 'Caption'
extra_fields:
  extra_title:
    type: text
    label: 'Common title'
  group_more:
    g_title: 'More'
    note:
      type: textarea
      label: 'Note'
YAML);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->container->get('file_system')->deleteRecursive($this->privateDirectory);
    parent::tearDown();
  }

  /**
   * The widget data of a page.
   */
  protected function widgetData(): array {
    return [
      '0' => [
        'title' => 'Component title',
        'group_media' => ['caption' => 'Component caption'],
      ],
      'extra_field' => [
        'extra_title' => 'Common title',
        'group_more' => ['note' => 'Common note'],
      ],
    ];
  }

  /**
   * The settings of the template.
   */
  protected function settings(): array {
    $settings = $this->container->get('vactory_dynamic_field.vactory_provider_manager')->loadSettings(self::WIDGET_ID);
    $this->assertFalse($settings['multiple']);
    return $settings;
  }

  /**
   * The export writes the common fields with the keys of a multiple template.
   */
  public function testExportWritesCommonFields(): void {
    $row = $this->container->get('vactory_page_import.export_helpers')
      ->normalizeExtraFields($this->widgetData(), $this->settings());
    $this->assertSame([
      'extra_title|text' => 'Common title',
      'g_more|note|textarea' => 'Common note',
    ], $row);
  }

  /**
   * The import puts the common fields back in extra_field.
   */
  public function testImportReadsCommonFields(): void {
    // The row of the paragraph as the export writes it.
    $row = [
      'title|text' => 'Component title',
      'g_media|caption|text' => 'Component caption',
      'extra_title|text' => 'Common title',
      'g_more|note|textarea' => 'Common note',
    ];
    $import = $this->container->get('vactory_page_import.helpers');

    $this->assertSame($this->widgetData(), json_decode($import->normalizeWidgetData($row, self::WIDGET_ID), TRUE));
    // Without the template, as before: everything in the component.
    $this->assertSame([
      '0' => [
        'title' => 'Component title',
        'group_media' => ['caption' => 'Component caption'],
        'extra_title' => 'Common title',
        'group_more' => ['note' => 'Common note'],
      ],
    ], json_decode($import->normalizeWidgetData($row), TRUE));
  }

}
