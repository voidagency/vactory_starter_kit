<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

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
   * The widgets path of a widget whose platform is missing is NULL.
   *
   * Drush commands, dummy content and the checklist call getWidgetsPath()
   * directly, without loadSettings().
   */
  public function testWidgetsPathOfMissingPlatform(): void {
    $manager = \Drupal::service('vactory_dynamic_field.vactory_provider_manager');
    $this->assertNull($manager->getWidgetsPath(static::$missingWidget));
  }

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

    // The markup is checked, not the page text: with BASE_FRONTEND_URL set,
    // the theme of a project may wrap the page in a preview of the front.
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('Widget Valid paragraph ' . $suffix);
    $this->assertSession()->responseContains('Widget Valid block ' . $suffix);
    $this->assertSession()->responseNotContains('Widget Missing paragraph ' . $suffix);
    $this->assertSession()->responseNotContains('Widget Missing block ' . $suffix);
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
   * Id of the last dblog entry, 0 without dblog.
   */
  protected function lastLogId(): int {
    if (!\Drupal::moduleHandler()->moduleExists('dblog')) {
      return 0;
    }
    return (int) \Drupal::database()->query('SELECT MAX(wid) FROM {watchdog}')->fetchField();
  }

}
