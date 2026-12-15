<?php

namespace Drupal\Tests\vactory_field\ExistingSite;

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * The "Excerpt" formatter of vactory_field on a real node page.
 *
 * Content types of the profile show their excerpt with this formatter
 * (vactory_news, vactory_event, vactory_job_ads...). The test gives a page a
 * long text field shown by the formatter, fills it with texts in several
 * formats (short, long, HTML cut in the middle of a tag, summary delimiter,
 * several paragraphs) and reads the page over HTTP, for two trim lengths.
 * JSON:API does not expose the output of formatters: nothing to read there.
 *
 * Characterization (Redmine #72292): written and passed on the code that
 * called text_summary(), unchanged with CoreCompat::textSummary().
 *
 * @group vactory_field
 */
class ExcerptFormatterPageTest extends VactoryExistingSiteBase {

  /**
   * Field shown by the formatter.
   */
  private const FIELD = 'field_vsk_excerpt_test';

  /**
   * Texts of the page, by delta: [value, format].
   */
  private const TEXTS = [
    ['<p>Short <strong>text</strong>.</p>', 'basic_html'],
    [
      '<p>First sentence of the excerpt. Second sentence is longer than the first one. Third sentence ends the paragraph here.</p>',
      'basic_html',
    ],
    [
      '<p>A <a href="/somewhere">link whose label is cut in the middle by the limit of the excerpt</a> then more text after it.</p>',
      'full_html',
    ],
    [
      'Plain text line one is here and long enough.' . "\n\n" . 'Plain text line two follows after an empty line.',
      'plain_text',
    ],
    [
      '<p>Before the delimiter.</p><!--break--><p>After the delimiter, a long text that goes on and on.</p>',
      'basic_html',
    ],
    [
      '<h2>Title</h2><p>Paragraph one, short.</p><ul><li>Item one</li><li>Item two of the list</li></ul><p>Last paragraph of the text.</p>',
      'full_html',
    ],
    ['Wordwithoutanyspaceatallthatgoesonandonbeyondthelimitofthetrim', 'plain_text'],
  ];

  /**
   * Page showing the texts.
   */
  protected NodeInterface $page;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $storage = FieldStorageConfig::create([
      'field_name' => self::FIELD,
      'entity_type' => 'node',
      'type' => 'text_long',
      'cardinality' => -1,
    ]);
    $storage->save();
    $this->markEntityForCleanup($storage);
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'vactory_page',
      'label' => 'Excerpt test',
    ])->save();
    $this->page = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Excerpt ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      self::FIELD => array_map(fn(array $text) => [
        'value' => $text[0],
        'format' => $text[1],
      ], self::TEXTS),
    ]);
  }

  /**
   * Trim length of 60 characters: cut at a sentence, else at the limit.
   */
  public function testShortTrim(): void {
    $this->assertSame(implode(' ', [
      'Short text.',
      'First sentence of the excerpt. [...]',
      'A link whose label is cut in the middle by the limit of the [...]',
      'Plain text line one is here and long enough. [...]',
      'Before the delimiter.After the delimiter, a long text that g [...]',
      'Title Paragraph one, short. Item one Item two of the list [...]',
      'Wordwithoutanyspaceatallthatgoesonandonbeyondthelimitofthetr [...]',
    ]), $this->excerpts(60));
  }

  /**
   * Default trim length of the formatter (350): texts shown whole.
   */
  public function testDefaultTrim(): void {
    $this->assertSame(implode(' ', [
      'Short text.',
      'First sentence of the excerpt. Second sentence is longer than the first one. Third sentence ends the paragraph here.',
      'A link whose label is cut in the middle by the limit of the excerpt then more text after it.',
      'Plain text line one is here and long enough. Plain text line two follows after an empty line.',
      'Before the delimiter.After the delimiter, a long text that goes on and on.',
      'Title Paragraph one, short. Item one Item two of the list Last paragraph of the text.',
      'Wordwithoutanyspaceatallthatgoesonandonbeyondthelimitofthetrim',
    ]), $this->excerpts(NULL));
  }

  /**
   * Shows the field with the formatter and reads the excerpts on the page.
   *
   * @param int|null $trim_length
   *   Trim length, NULL for the default setting of the formatter.
   *
   * @return string
   *   The HTML of the field, white space collapsed.
   */
  private function excerpts(?int $trim_length): string {
    $display = EntityViewDisplay::load('node.vactory_page.default');
    $component = [
      'type' => 'vactory_field_excerpt_formatter',
      'label' => 'hidden',
      'weight' => 100,
      'settings' => $trim_length ? ['trim_length' => (string) $trim_length] : [],
    ];
    $display->setComponent(self::FIELD, $component)->save();

    $this->drupalGet($this->page->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    // Field wrapper of the theme ("vactory-page__field-...") or of core
    // ("field--name-field-...").
    $field = $this->getSession()->getPage()->find('xpath', '//*[contains(@class, "field-vsk-excerpt-test")]');
    $this->assertNotNull($field, 'Excerpt field printed on the page.');
    $html = trim(preg_replace('/\s+/', ' ', html_entity_decode($field->getHtml(), ENT_QUOTES)));
    return $html;
  }

}
