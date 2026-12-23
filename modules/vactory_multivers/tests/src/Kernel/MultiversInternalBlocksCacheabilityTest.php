<?php

namespace Drupal\Tests\vactory_multivers\Kernel;

use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_core\Kernel\ModuleInstallTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The internal blocks of a multivers node carry the cacheability of theirs.
 *
 * The module adds the header, footer and toolbox of the multivers of a node
 * to its internal blocks, from the dynamic fields of the multivers term.
 * Their cacheability (the term, the contexts and tags of the processed
 * dynamic fields) was not added to the field: the JSON:API response stayed
 * cached after a change of the term, or with the content of another context
 * (Redmine #73145).
 *
 * @group vactory_multivers
 */
#[RunTestsInSeparateProcesses]
class MultiversInternalBlocksCacheabilityTest extends ModuleInstallTestBase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->container->get('module_installer')->install(['vactory_multivers', 'vactory_multivers_test']);
  }

  /**
   * The cacheability of the internal blocks field, through the real path.
   */
  public function testInternalBlocksCacheability(): void {
    // A widget of the site (vactory_multivers_test): process() gives its
    // content, and its cacheability only through the object it is given;
    // hook_df_jsonapi_output_alter() of the test module adds a tag to it. A
    // widget unknown to the site: process() gives an empty value. Both vary by
    // the "q" query argument (DynamicFieldManager::process()).
    $known = ['widget_id' => 'vactory_multivers_test:simple', 'widget_data' => '{"0":{"title":"Header"}}'];
    $widget = ['widget_id' => 'unknown_module:unknown', 'widget_data' => '{"a":1}'];
    $term = Term::create([
      'vid' => 'multivers',
      'name' => 'Multivers',
      'field_multivers_header' => $known,
      'field_multivers_footer' => $widget,
      'field_multivers_toolbox' => $widget,
    ]);
    $term->save();
    // The module creates a node for a new term at shutdown, after the test
    // and its container: the node is created below.
    $shutdown_functions = &drupal_register_shutdown_function();
    $shutdown_functions = [];
    $node = Node::create([
      'type' => 'vactory_multivers',
      'title' => 'Page',
      'field_multivers' => $term->id(),
    ]);
    $node->save();

    $field = $node->get('internal_blocks');
    $access = $field->access('view', NULL, TRUE);
    $blocks = $field->getValue()[0] ?? [];

    $multivers_blocks = array_values(array_filter($blocks, fn($block) => str_starts_with($block['id'] ?? '', 'vactory_multivers_')));
    $header = json_decode($multivers_blocks[0]['content']['widget_data'] ?? '', TRUE);
    $this->assertSame('vactory_multivers_test:simple', $header['template'] ?? NULL, 'The header is processed.');
    $this->assertSame('Header', $header['components'][0]['title'] ?? NULL);
    $empty = ['widget_id' => '', 'widget_data' => '{}'];
    $this->assertSame([
      [
        'id' => 'vactory_multivers_header',
        'label' => 'Vactory multivers header',
        'region' => 'header',
        'content' => $multivers_blocks[0]['content'] ?? NULL,
        'classes' => '',
        'body_classes' => '',
        'html_classes' => '',
        'container' => 'no_container',
        'container_spacing' => 'small_space',
      ],
      [
        'id' => 'vactory_multivers_footer',
        'label' => 'Vactory multivers footer',
        'region' => 'footer',
        'weight' => -2,
        'content' => $empty,
        'classes' => '',
        'body_classes' => '',
        'html_classes' => '',
        'container' => 'no_container',
        'container_spacing' => 'small_space',
      ],
      [
        'id' => 'vactory_multivers_toolbox',
        'label' => 'Vactory multivers toolbox',
        'region' => 'footer',
        'weight' => 0,
        'content' => $empty,
        'classes' => '',
        'body_classes' => '',
        'html_classes' => '',
        'container' => 'narrow_width',
        'container_spacing' => 'small_space',
      ],
    ], $multivers_blocks);

    $this->assertContains('url.query_args:q', $access->getCacheContexts(), 'The contexts of the processed dynamic fields.');
    $this->assertContains('taxonomy_term:' . $term->id(), $access->getCacheTags(), 'The multivers term.');
    $this->assertContains('vactory_multivers_test_widget', $access->getCacheTags(), 'The tag a hook adds to the processed widget.');
    $this->assertContains('config:vactory_multivers.settings', $access->getCacheTags(), 'The settings of the module.');
  }

}
