<?php

namespace Drupal\Tests\vactory_annual_report\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;

/**
 * Rendering an annual report element, with or without its thematic.
 *
 * The node preprocess hook links the element to the listing of its thematic
 * (field_ar_thematic). The field is required in the form only: an element
 * saved by code without it stopped the rendering on an error, and every page
 * that listed it (the smart search) answered 500 (Redmine #72857).
 *
 * @group vactory_annual_report
 */
class AnnualReportNodeRenderTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads
   * rendered HTML, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // The lazy_image formatter of vactory_core, used by the displays of the
    // module, loads responsive image styles; the profile installs the module.
    $this->installWithDependencies(['responsive_image', 'node']);
    // The view of the module lists in the card view mode, installed by the
    // profile.
    $this->installProfileConfig(['core.entity_view_mode.node.card']);
    $this->installWithDependencies(['vactory_annual_report']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
  }

  /**
   * View modes of the element, with and without thematic.
   */
  public static function providerThematic(): array {
    return [
      'smart search, without thematic' => ['smart_search', FALSE],
      'smart search, with thematic' => ['smart_search', TRUE],
      'card, without thematic' => ['card', FALSE],
      'card, with thematic' => ['card', TRUE],
    ];
  }

  /**
   * The element renders; the card links to the listing of its thematic.
   *
   * @dataProvider providerThematic
   */
  public function testRender(string $viewMode, bool $withThematic): void {
    $values = [
      'type' => 'vactory_annual_report',
      'title' => 'Annual report element',
      'status' => 1,
    ];
    if ($withThematic) {
      $thematic = Term::create(['vid' => 'vactory_ar_thematic', 'name' => 'Thematic']);
      $thematic->save();
      $values['field_ar_thematic'] = $thematic->id();
    }
    $node = Node::create($values);
    $node->save();

    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('node')
      ->view($node, $viewMode);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    // The card template of the module shows no title.
    $this->assertStringContainsString($viewMode === 'card' ? '<article class="item">' : 'Annual report element', $html);
    if ($viewMode === 'card') {
      $this->assertSame($withThematic, str_contains($html, 'class="tag"'));
    }
  }

}
