<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * A widget whose file field is empty renders without the file.
 *
 * The formatter loaded the media of the file field with an empty id: warning
 * "array_flip(): Can only flip string and integer values" on every display,
 * and an AssertionError where assertions are on (Redmine #72455).
 *
 * @group vactory_dynamic_field
 */
class EmptyFileFieldRenderTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_dynamic_field_default'];

  /**
   * Widget 25 of vactory_dynamic_field_default, with a file field.
   */
  private const WIDGET = 'vactory_default:25';

  /**
   * The page answers 200, with the widget and without a file link.
   */
  public function testPageWithEmptyFileField(): void {
    $title = 'Empty file ' . $this->randomMachineName(8);
    $page = $this->createPageWithWidget($title);

    $this->drupalGet($page->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains($title);
    $this->assertSession()->responseNotContains('icon-download');
  }

  /**
   * Rendering the page raises no PHP warning.
   */
  public function testRenderWithoutWarning(): void {
    $title = 'Empty file ' . $this->randomMachineName(8);
    $page = $this->createPageWithWidget($title);

    $warnings = [];
    set_error_handler(function (int $errno, string $message, string $file, int $line) use (&$warnings): bool {
      $warnings[] = $message . ' (' . basename($file) . ':' . $line . ')';
      return TRUE;
    }, E_WARNING | E_NOTICE | E_USER_WARNING);
    try {
      $build = \Drupal::entityTypeManager()->getViewBuilder('node')->view($page, 'full');
      $html = (string) \Drupal::service('renderer')->renderInIsolation($build);
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $warnings);
    $this->assertStringContainsString($title, $html);
  }

  /**
   * Creates a published page with the widget, its file field empty.
   */
  private function createPageWithWidget(string $title): NodeInterface {
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_title' => $title,
      'field_vactory_component' => [
        'widget_id' => self::WIDGET,
        'widget_data' => json_encode([
          0 => [
            '_weight' => 1,
            'tag' => 'Tag',
            'titre' => $title,
            'description' => [
              'value' => '<p>Description</p>',
              'format' => 'full_html',
            ],
            'link' => ['url' => '', 'title' => ''],
            'mode' => 0,
            // Stored value of an empty file field: a selection without id.
            'file' => [
              'media_library' => [
                'selection' => [['target_id' => NULL, 'weight' => 0]],
              ],
            ],
            'background_img' => [],
            'background_color' => '',
            'col' => 'col-md-12',
          ],
        ]),
      ],
    ]);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);
    return $this->createNode([
      'type' => 'vactory_page',
      'title' => 'DF empty file ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => [
        [
          'target_id' => $paragraph->id(),
          'target_revision_id' => $paragraph->getRevisionId(),
        ],
      ],
    ]);
  }

}
