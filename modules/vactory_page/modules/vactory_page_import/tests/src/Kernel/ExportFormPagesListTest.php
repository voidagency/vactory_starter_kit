<?php

namespace Drupal\Tests\vactory_page_import\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\vactory_page_import\Form\Export;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The export form lists the pages (Redmine #73157).
 *
 * The form of /admin/structure/vactory_page/export read the pages with
 * \PDO::FETCH_KEY_PAIR, a fetch mode the database layer of Drupal 11.4 no
 * longer supports: the form failed, nothing could be exported. Builds the
 * form of the route, as the page does.
 *
 * @group vactory_page_import
 */
#[RunTestsInSeparateProcesses]
class ExportFormPagesListTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'vactory_dynamic_field',
    'vactory_page_import',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['filter', 'node']);
    NodeType::create(['type' => 'vactory_page', 'name' => 'Page'])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
  }

  /**
   * The table of the form has one row per page, in the default language.
   */
  public function testPagesAreListed(): void {
    $home = Node::create(['type' => 'vactory_page', 'title' => 'Home']);
    $home->save();
    $about = Node::create(['type' => 'vactory_page', 'title' => 'About']);
    $about->save();
    // Not a page: not listed.
    Node::create(['type' => 'article', 'title' => 'News'])->save();

    $form = $this->container->get('form_builder')->getForm(Export::class);

    $this->assertEquals([
      $home->id() => ['nid' => $home->id(), 'title' => 'Home'],
      $about->id() => ['nid' => $about->id(), 'title' => 'About'],
    ], $form['pages']['#options']);
  }

  /**
   * Without pages, the table is empty.
   */
  public function testWithoutPages(): void {
    $form = $this->container->get('form_builder')->getForm(Export::class);
    $this->assertSame([], $form['pages']['#options']);
  }

}
