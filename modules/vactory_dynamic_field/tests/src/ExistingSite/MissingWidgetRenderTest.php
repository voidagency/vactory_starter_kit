<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../Traits/MissingWidgetFixtureTrait.php';

/**
 * HTML rendering (Manage display) of a widget whose module is not enabled.
 *
 * The page is fetched over HTTP, as a visitor: the content block is placed
 * in a region, as on the project where the home page answered 500
 * (Redmine #72244). The field of the missing widget renders nothing, the
 * error is logged, and a valid widget still renders.
 *
 * @group vactory_dynamic_field
 */
class MissingWidgetRenderTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * A page and a placed block using a missing widget answer 200.
   */
  public function testPageWithMissingWidget(): void {
    $this->requireMissingWidgetModule();
    $suffix = $this->randomMachineName(8);
    $last_log = $this->lastLogId();

    $page = $this->createPageWithParagraphs([
      $this->createComponentParagraph(static::$validWidget, 'Valid paragraph ' . $suffix),
      $this->createComponentParagraph(static::$missingWidget, 'Missing paragraph ' . $suffix),
    ]);
    $this->placeBlock($this->createComponentBlock(static::$missingWidget, 'Missing block ' . $suffix));
    $this->placeBlock($this->createComponentBlock(static::$validWidget, 'Valid block ' . $suffix));

    $this->drupalGet($page->toUrl());

    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Widget Valid paragraph ' . $suffix);
    $this->assertSession()->pageTextContains('Widget Valid block ' . $suffix);
    $this->assertSession()->pageTextNotContains('Widget Missing paragraph ' . $suffix);
    $this->assertSession()->pageTextNotContains('Widget Missing block ' . $suffix);
    if (\Drupal::moduleHandler()->moduleExists('dblog')) {
      $logged = \Drupal::database()->select('watchdog', 'w')
        ->condition('wid', $last_log, '>')
        ->condition('type', 'vactory_dynamic_field')
        ->condition('variables', '%' . \Drupal::database()->escapeLike(static::$missingWidget) . '%', 'LIKE')
        ->countQuery()->execute()->fetchField();
      $this->assertGreaterThan(0, (int) $logged, 'The missing widget is logged.');
    }
  }

  /**
   * Places a content block in the content region of the default theme.
   */
  protected function placeBlock($block_content): void {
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
      'visibility' => [],
    ]);
    $block->save();
    $this->markEntityForCleanup($block);
  }

  /**
   * Id of the last dblog entry, 0 without dblog.
   */
  protected function lastLogId(): int {
    if (!\Drupal::moduleHandler()->moduleExists('dblog')) {
      return 0;
    }
    return (int) \Drupal::database()->query('SELECT MAX(wid) FROM {watchdog}')->fetchField();
  }

}
