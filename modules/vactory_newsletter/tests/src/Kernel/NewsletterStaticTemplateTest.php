<?php

namespace Drupal\Tests\vactory_newsletter\Kernel;

use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The newsletter widget added with "Auto populate" renders.
 *
 * With "Auto populate", the dynamic field modal saves only
 * {"auto-populate": true}; the formatter then renders the static.html.twig
 * of the widget. The newsletter widget had none: the page showed "Static
 * template doesn't exist" (Redmine #72715).
 *
 * @group vactory_newsletter
 */
#[RunTestsInSeparateProcesses]
class NewsletterStaticTemplateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'entity_test',
    'vactory_dynamic_field',
    'vactory_newsletter',
  ];

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the field setting allowed_providers has no schema yet.
   *
   * Known gap, listed in
   * vactory_core/tests/fixtures/shipped-config-missing-schema.txt.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('entity_test');
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'entity_test',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'entity_test',
      'bundle' => 'entity_test',
    ])->save();
  }

  /**
   * The auto-populated newsletter widget renders its static template.
   */
  public function testAutoPopulatedNewsletterRenders(): void {
    $entity = EntityTest::create([
      'field_df' => [
        'widget_id' => 'newsletter_webform:newsletter',
        'widget_data' => json_encode(['auto-populate' => TRUE]),
      ],
    ]);
    $entity->save();

    $build = $entity->get('field_df')->view(['type' => 'field_wysiwyg_dynamic_formatter']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('field_df', $html, 'The field renders.');
    $this->assertStringNotContainsString("Static template doesn't exist", $html);
  }

}
