<?php

namespace Drupal\Tests\vactory_dynamic_field\Traits;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Session\AccountInterface;
use Drupal\paragraphs\Entity\Paragraph;

/**
 * Content whose Dynamic Field uses the widget of a module not enabled.
 *
 * A project kept the widget vactory_splashscreen:splash-screen in a content
 * block after disabling vactory_splashscreen: the home page answered 500
 * (Redmine #72244). For ExistingSite tests (weitzman/drupal-test-traits).
 */
trait MissingWidgetFixtureTrait {

  /**
   * Widget of vactory_splashscreen, a module of the profile not enabled.
   *
   * @var string
   */
  protected static string $missingWidget = 'vactory_splashscreen:splash-screen';

  /**
   * Valid widget of vactory_banner, enabled by the profile.
   *
   * @var string
   */
  protected static string $validWidget = 'vactory_banner:default';

  /**
   * Skips the test if the module of the missing widget is enabled.
   */
  protected function requireMissingWidgetModule(): void {
    if (\Drupal::moduleHandler()->moduleExists('vactory_splashscreen')) {
      $this->markTestSkipped('vactory_splashscreen is enabled on this site.');
    }
  }

  /**
   * Logs in over HTTP by a one-time link.
   *
   * With BASE_FRONTEND_URL set, vactory_decoupled sends the login and user
   * pages to the front: the redirect of the link is not followed.
   */
  protected function logInByOneTimeLink(AccountInterface $account): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(user_pass_reset_url($account) . '/login');
    $client->followRedirects(TRUE);
  }

  /**
   * Dynamic Field value of a widget; the valid widget shows "Widget $title".
   */
  protected function dynamicFieldValue(string $widget_id, string $title): array {
    return [
      'widget_id' => $widget_id,
      'widget_data' => json_encode([
        0 => [
          '_weight' => 1,
          'group_banner_title' => ['custom_title' => 'Widget ' . $title],
        ],
      ]),
    ];
  }

  /**
   * Creates a vactory_component paragraph using a widget.
   */
  protected function createComponentParagraph(string $widget_id, string $title): Paragraph {
    $paragraph = Paragraph::create([
      'type' => 'vactory_component',
      'field_vactory_title' => $title,
      'field_vactory_component' => $this->dynamicFieldValue($widget_id, $title),
    ]);
    $paragraph->save();
    $this->markEntityForCleanup($paragraph);
    return $paragraph;
  }

  /**
   * Creates a published page with the given paragraphs.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph[] $paragraphs
   *   The paragraphs, in order.
   */
  protected function createPageWithParagraphs(array $paragraphs) {
    return $this->createNode([
      'type' => 'vactory_page',
      'title' => 'DF missing widget ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'field_vactory_paragraphs' => array_map(fn(Paragraph $paragraph) => [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ], $paragraphs),
    ]);
  }

  /**
   * Creates a content block (vactory_block_component) using a widget.
   */
  protected function createComponentBlock(string $widget_id, string $title): BlockContent {
    $block_content = BlockContent::create([
      'type' => 'vactory_block_component',
      'info' => $title,
      'field_dynamic_block_components' => $this->dynamicFieldValue($widget_id, $title),
    ]);
    $block_content->save();
    $this->markEntityForCleanup($block_content);
    return $block_content;
  }

  /**
   * Places a content block in the content region of the default theme.
   *
   * @param \Drupal\block_content\Entity\BlockContent $block_content
   *   The content block.
   * @param string $pages
   *   Paths the block is shown on, one per line; empty: every page.
   *
   * @return string
   *   The id of the placed block.
   */
  protected function placeBlock(BlockContent $block_content, string $pages = ''): string {
    $visibility = $pages === '' ? [] : [
      'request_path' => [
        'id' => 'request_path',
        'negate' => FALSE,
        'pages' => $pages,
      ],
    ];
    $block = Block::create([
      'id' => 'df_missing_' . strtolower($this->randomMachineName(10)),
      'theme' => \Drupal::config('system.theme')->get('default'),
      'region' => 'content',
      'weight' => -100,
      'plugin' => 'block_content:' . $block_content->uuid(),
      'settings' => [
        'id' => 'block_content:' . $block_content->uuid(),
        'label' => $block_content->label(),
        'label_display' => '0',
        'provider' => 'block_content',
        'view_mode' => 'full',
      ],
      'visibility' => $visibility,
    ]);
    $block->save();
    $this->markEntityForCleanup($block);
    return $block->id();
  }

}
