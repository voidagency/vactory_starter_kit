<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Views embedded by vactory_render('views', ...) on real pages.
 *
 * Vactory::renderView() is called by the Twig function vactory_render() only;
 * projects call it from their templates, Dynamic Field templates included.
 * The test puts such a template on a Dynamic Field, places it on a page and
 * reads the page over HTTP, as a visitor and as an administrator: view and
 * display (in both orders), missing view, missing display, view the visitor
 * may not see, view with a contextual filter and no argument.
 *
 * Characterization (Redmine #72292): written and passed on the code that
 * called views_embed_view(), unchanged with the '#type' => 'view' element.
 *
 * @group vactory_core
 */
class RenderViewTwigTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_dynamic_field',
    'vactory_page',
  ];

  /**
   * Slots of the template: CSS class => vactory_render() arguments.
   */
  private const SLOTS = [
    'vsk-rv-recent' => "'content_recent', 'block_1'",
    'vsk-rv-swapped' => "'block_1', 'content_recent'",
    'vsk-rv-missing-view' => "'vsk_missing_view', 'default'",
    'vsk-rv-missing-display' => "'content_recent', 'vsk_missing_display'",
    'vsk-rv-denied' => "'content', 'page_1'",
    'vsk-rv-argument' => "'taxonomy_term', 'page_1'",
  ];

  /**
   * HTML of a view that prints no result and no empty text.
   */
  private const EMPTY_VIEW = '<div class="views-element-container"></div>';

  /**
   * Published page listed by the "Recent content" view.
   */
  protected NodeInterface $listed;

  /**
   * Page whose Dynamic Field template embeds the views.
   */
  protected NodeInterface $page;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->listed = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Listed ' . $this->randomMachineName(10),
      'status' => 1,
      'moderation_state' => 'published',
    ]);
    $this->page = $this->createPageEmbeddingViews();
  }

  /**
   * A visitor sees the views open to visitors, nothing for the others.
   */
  public function testVisitorPage(): void {
    $slots = $this->pageSlots();

    foreach (['vsk-rv-recent', 'vsk-rv-swapped'] as $slot) {
      $this->assertViewDisplay('content_recent', 'block_1', $slots[$slot], $slot);
      $this->assertStringContainsString($this->listed->label(), $slots[$slot], $slot);
    }
    $this->assertSame('', $slots['vsk-rv-missing-view']);
    $this->assertSame('', $slots['vsk-rv-missing-display']);
    // "Content" needs "access content overview".
    $this->assertSame('', $slots['vsk-rv-denied']);
    // No argument is passed: the contextual filter answers "not found", only
    // the empty container of the view is printed.
    $this->assertSame(self::EMPTY_VIEW, $slots['vsk-rv-argument']);
  }

  /**
   * An administrator also sees the view refused to visitors.
   */
  public function testAdministratorPage(): void {
    $this->logInByOneTimeLink($this->createUser([], NULL, TRUE));
    $slots = $this->pageSlots();

    $this->assertViewDisplay('content_recent', 'block_1', $slots['vsk-rv-recent'], 'vsk-rv-recent');
    $this->assertViewDisplay('content', 'page_1', $slots['vsk-rv-denied'], 'vsk-rv-denied');
    $this->assertStringContainsString($this->listed->label(), $slots['vsk-rv-denied']);
    $this->assertSame('', $slots['vsk-rv-missing-view']);
    $this->assertSame('', $slots['vsk-rv-missing-display']);
    $this->assertSame(self::EMPTY_VIEW, $slots['vsk-rv-argument']);
  }

  /**
   * The render array returned to Twig, and the missing display argument.
   */
  public function testRenderArray(): void {
    $vactory = \Drupal::service('vactory');
    $expected = [
      '#type' => 'view',
      '#name' => 'content_recent',
      '#display_id' => 'block_1',
      '#arguments' => [],
    ];
    $this->assertSame($expected, $vactory->renderView('content_recent', 'block_1'));
    $this->assertSame($expected, $vactory->renderView('block_1', 'content_recent'));
    $this->assertNull($vactory->renderView('vsk_missing_view', 'default'));
    $this->assertNull($vactory->renderView('content_recent', 'vsk_missing_display'));

    $this->expectException(\InvalidArgumentException::class);
    $vactory->renderView('content_recent', NULL);
  }

  /**
   * Creates a page with a Dynamic Field whose template embeds the views.
   */
  private function createPageEmbeddingViews(): NodeInterface {
    $name = 'vsk-render-view-' . strtolower($this->randomMachineName(8));
    $widget_id = $this->createVolatileDf([
      'name' => 'Render view test',
      'multiple' => FALSE,
      'category' => 'Test',
      'enabled' => TRUE,
      'fields' => [
        'title' => ['type' => 'text', 'label' => 'Title'],
      ],
    ], $name);
    $template = '';
    foreach (self::SLOTS as $class => $arguments) {
      $template .= '<div class="' . $class . '">{{ vactory_render(\'views\', ' . $arguments . ") }}</div>\n";
    }
    $directory = \Drupal::service('file_system')->realpath('private://volatile-df/' . $name);
    file_put_contents($directory . '/template.html.twig', $template);

    $paragraph = $this->createParagraph([
      'type' => 'vactory_component',
      'field_vactory_component' => [
        'widget_id' => $widget_id,
        'widget_data' => json_encode([['title' => 'Render view']]),
      ],
    ]);
    return $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Render view page ' . $this->randomMachineName(8),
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

  /**
   * Reads the page and returns the HTML of each slot, trimmed.
   *
   * @return string[]
   *   HTML keyed by slot class.
   */
  private function pageSlots(): array {
    $this->drupalGet($this->page->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $slots = [];
    foreach (array_keys(self::SLOTS) as $class) {
      $element = $this->getSession()->getPage()->find('css', '.' . $class);
      $this->assertNotNull($element, "Slot $class printed on the page.");
      $slots[$class] = trim($element->getHtml());
    }
    return $slots;
  }

  /**
   * Asserts the HTML is the one of a view display.
   */
  private function assertViewDisplay(string $view_id, string $display, string $html, string $slot): void {
    $this->assertMatchesRegularExpression('/class="[^"]*\bview-id-' . preg_quote($view_id, '/') . '\b[^"]*\bview-display-id-' . preg_quote($display, '/') . '\b/', $html, $slot);
  }

  /**
   * Logs in by a one-time link, without following the front redirect.
   */
  private function logInByOneTimeLink(AccountInterface $account): void {
    $client = $this->getSession()->getDriver()->getClient();
    $client->followRedirects(FALSE);
    $this->drupalGet(user_pass_reset_url($account) . '/login');
    $client->followRedirects(TRUE);
  }

}
