<?php

namespace Drupal\Tests\vactory_content_inline_edit\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\Tests\vactory_dynamic_field\Traits\MissingWidgetFixtureTrait;
use weitzman\DrupalTestTraits\ExistingSiteBase;

// The CI bootstrap does not register module test namespaces.
require_once __DIR__ . '/../../../../vactory_dynamic_field/tests/src/Traits/MissingWidgetFixtureTrait.php';

/**
 * Inline edit of a page holding a widget whose module is not enabled.
 *
 * Over HTTP, as an administrator (Redmine #72244): the page answers 200
 * without PHP warning; the paragraph of the missing widget is shown, not
 * editable, with a message; the valid widget keeps its editable fields.
 *
 * @group vactory_content_inline_edit
 */
class MissingWidgetInlineEditTest extends ExistingSiteBase {

  use MissingWidgetFixtureTrait;

  /**
   * Whether this test installed vactory_content_inline_edit.
   *
   * @var bool
   */
  protected bool $installedModule = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->requireMissingWidgetModule();
    if (!\Drupal::moduleHandler()->moduleExists('vactory_content_inline_edit')) {
      \Drupal::service('module_installer')->install(['vactory_content_inline_edit']);
      $this->installedModule = TRUE;
    }
    // The route asks for "administer site content", a permission no module
    // declares: only an administrator role opens it.
    $this->logInByOneTimeLink($this->createUser([], NULL, TRUE));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Leave the site as it was.
    if ($this->installedModule) {
      \Drupal::service('module_installer')->uninstall(['vactory_content_inline_edit']);
    }
    parent::tearDown();
  }

  /**
   * Inline edit page and its data endpoint.
   */
  public function testPageWithMissingWidget(): void {
    $valid = $this->createComponentParagraph(static::$validWidget, 'Valid paragraph');
    $missing = $this->createComponentParagraph(static::$missingWidget, 'Missing paragraph');
    $page = $this->createPageWithParagraphs([$valid, $missing]);

    $this->drupalGet('admin/content/inline-edit', ['query' => ['node' => $page->id()]]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextNotContains('Undefined');
    $this->assertSession()->pageTextNotContains('Warning:');
    $this->assertSession()->pageTextContains('The widget ' . static::$missingWidget . ' is not found');
    $this->assertSession()->elementExists('css', '.paragraph-widget-missing[data-no-control="true"]');
    // The valid widget: name from its settings.yml, editable field.
    $this->assertSession()->pageTextContains('Banner default');
    $this->assertSession()->elementExists('css', 'input.paragraph-field[data-paragraph-id="' . $valid->id() . '"][value="Widget Valid paragraph"]');
    $this->assertSession()->elementNotExists('css', '.paragraph-field[data-paragraph-id="' . $missing->id() . '"]');

    $this->drupalGet('vactory-content-inline-edit/api', ['query' => ['node_id' => $page->id()]]);
    $this->assertSession()->statusCodeEquals(200);
    $paragraphs = Json::decode($this->getSession()->getPage()->getContent())[0]['paragraphs'];
    $this->assertEquals([
      'paragraphId' => $missing->id(),
      'widgetId' => static::$missingWidget,
      'missing' => TRUE,
      'type' => 'vactory_component',
    ], $paragraphs[1]);
    $this->assertSame('Banner default', $paragraphs[0]['name']);
    $this->assertSame([
      'type' => 'text',
      'value' => 'Widget Valid paragraph',
      'label' => 'Custom Titre',
    ], $paragraphs[0]['elements']['components'][0]['group_banner_title']['custom_title']);
  }

}
