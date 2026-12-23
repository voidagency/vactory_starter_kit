<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The newsletter blocks filtered by taxonomy list newsletters.
 *
 * Their content type filter named a type the profile does not ship: both
 * blocks were always empty. The update hook fixes the view of an existing
 * site, and keeps a filter that a project set to one of its types (Redmine
 * #72851).
 *
 * @group vactory_mailchimp_newsletter
 */
#[RunTestsInSeparateProcesses]
class NewsletterTaxonomyBlocksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'options',
    'datetime',
    'taxonomy',
    'views',
    'better_exposed_filters',
    'mailchimp',
    'vactory_mailchimp',
    'vactory_mailchimp_newsletter',
  ];

  /**
   * The block displays of the view.
   */
  private const DISPLAYS = [
    'nl_block_filtred_by_taxonomy_card_image',
    'nl_block_filtred_by_taxonomy_card_simple',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'node', 'filter', 'views']);
    NodeType::create(['type' => 'newsletter', 'name' => 'Newsletter'])->save();
    // The view as the module ships it.
    $data = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/config/install/views.view.newsletter.yml'));
    View::create($data)->save();
  }

  /**
   * Each block lists the published newsletter of its term.
   */
  public function testBlocksListNewsletterOfTerm(): void {
    // The field the blocks filter on; projects add it to their newsletters.
    Vocabulary::create(['vid' => 'themes', 'name' => 'Themes'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_vactory_theme',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_vactory_theme',
      'entity_type' => 'node',
      'bundle' => 'newsletter',
    ])->save();
    $term = Term::create(['vid' => 'themes', 'name' => 'Economy']);
    $term->save();
    $node = Node::create([
      'type' => 'newsletter',
      'title' => 'Newsletter of the term',
      'status' => 1,
      'field_vactory_theme' => $term->id(),
    ]);
    $node->save();

    $block_manager = $this->container->get('plugin.manager.block');
    foreach (self::DISPLAYS as $display_id) {
      $build = $block_manager->createInstance('vactory_mailchimp_newsletter_block_filtred_by_taxonomy', [
        'newsletter_block_selected' => $display_id,
        'filtred_term' => $term->id(),
      ])->build();
      // The block template renders this display with this argument.
      $result = views_get_view_result('newsletter', $build['#content']['newsletter_block_id'], $build['#content']['newsletter_id']);

      $this->assertSame([(int) $node->id()], array_map(fn ($row) => (int) $row->nid, $result), $display_id);
    }
  }

  /**
   * The update hook sets a filter on missing types to "newsletter".
   */
  public function testUpdateFixesFilterOnMissingType(): void {
    $this->setTypeFilter(['missing_type' => 'missing_type']);

    $message = $this->runUpdate();

    foreach (self::DISPLAYS as $display_id) {
      $this->assertSame(['newsletter' => 'newsletter'], $this->getTypeFilter($display_id), $display_id);
    }
    $this->assertStringContainsString('nl_block_filtred_by_taxonomy_card_image', $message);
  }

  /**
   * The update hook keeps a filter on a content type of the site.
   */
  public function testUpdateKeepsFilterOnSiteType(): void {
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->setTypeFilter(['article' => 'article']);

    $this->runUpdate();

    foreach (self::DISPLAYS as $display_id) {
      $this->assertSame(['article' => 'article'], $this->getTypeFilter($display_id), $display_id);
    }
  }

  /**
   * Sets the content type filter of both block displays.
   */
  protected function setTypeFilter(array $types): void {
    $config = $this->config('views.view.newsletter');
    foreach (self::DISPLAYS as $display_id) {
      $config->set("display.$display_id.display_options.filters.type.value", $types);
    }
    $config->save();
  }

  /**
   * Returns the content type filter of a block display.
   */
  protected function getTypeFilter(string $display_id): array {
    return $this->config('views.view.newsletter')->get("display.$display_id.display_options.filters.type.value");
  }

  /**
   * Runs the update hook, returns its message.
   */
  protected function runUpdate(): string {
    $this->container->get('module_handler')->loadInclude('vactory_mailchimp_newsletter', 'install');
    return (string) vactory_mailchimp_newsletter_update_10001();
  }

}
