<?php

namespace Drupal\Tests\vactory_header\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Renders the headers when the main menu has field_injected_block.
 *
 * The field is shipped by vactory_field and added to the menu by the project.
 * The templates of the headers received the field as a FieldItemList, which
 * Twig cannot print (Redmine #72191).
 *
 * @group vactory_header
 */
#[RunTestsInSeparateProcesses]
class InjectedBlockRenderTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads
   * rendered HTML, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // As on a site of the profile: see MenuWrapperClassRenderTest.
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'block_content',
      'menu_manipulator',
      'vactory_header',
      'block_field',
    ]);
    foreach (['main', 'toolbox'] as $menu) {
      if (!Menu::load($menu)) {
        Menu::create(['id' => $menu, 'label' => $menu])->save();
      }
    }
    // The storage shipped by vactory_field, and the instance a project adds.
    FieldStorageConfig::create([
      'field_name' => 'field_injected_block',
      'entity_type' => 'menu_link_content',
      'type' => 'block_field',
      'cardinality' => 1,
    ])->save();
    // Drupal 11.3 makes each menu a bundle of menu_link_content.
    $bundled = (bool) $this->container->get('entity_type.manager')
      ->getDefinition('menu_link_content')->getBundleEntityType();
    FieldConfig::create([
      'field_name' => 'field_injected_block',
      'entity_type' => 'menu_link_content',
      'bundle' => $bundled ? 'main' : 'menu_link_content',
      'label' => 'Injected block',
    ])->save();
  }

  /**
   * Adds a link to the main menu.
   */
  protected function addLink(string $title, array $values = []): MenuLinkContent {
    $link = MenuLinkContent::create($values + [
      'title' => $title,
      'link' => ['uri' => 'internal:/' . strtolower($title)],
      'menu_name' => 'main',
      'expanded' => TRUE,
    ]);
    $link->save();
    return $link;
  }

  /**
   * Renders a block plugin of vactory_header.
   */
  protected function renderBlock(string $plugin_id): string {
    $block = $this->container->get('plugin.manager.block')->createInstance($plugin_id, []);
    $build = $block->build();
    return (string) $this->container->get('renderer')->renderInIsolation($build);
  }

  /**
   * Data provider: the variants whose templates print the injected block.
   */
  public static function variants(): array {
    return [
      'variant 2' => ['vactory_header_block2'],
      'variant 3' => ['vactory_header_block3'],
      'variant 6' => ['vactory_header_block6'],
      'variant 7' => ['vactory_header_block7'],
      'variant 8' => ['vactory_header_block8'],
    ];
  }

  /**
   * A link without a block: the header renders, without the block markup.
   *
   * @dataProvider variants
   */
  public function testEmptyInjectedBlock(string $plugin_id): void {
    $this->addLink('Plain');

    $html = $this->renderBlock($plugin_id);
    $this->assertStringContainsString('Plain', $html, 'The menu is rendered.');
    $this->assertStringNotContainsString('mega-', $html, 'No mega menu for a link without a block.');
    $this->assertStringNotContainsString('block-menu-injected', $html);
    $this->assertStringNotContainsString('Powered by', $html);
  }

  /**
   * A link with a block: the header renders the block under the link.
   *
   * As header 1 does: the block is rendered from its plugin ID.
   *
   * @dataProvider variants
   */
  public function testFilledInjectedBlock(string $plugin_id): void {
    $this->addLink('Injected', [
      'field_injected_block' => [
        'plugin_id' => 'system_powered_by_block',
        'settings' => ['label_display' => FALSE],
      ],
    ]);

    $html = $this->renderBlock($plugin_id);
    $this->assertStringContainsString('Injected', $html, 'The menu is rendered.');
    // Each variant prints the menu twice: desktop and mobile macros.
    $this->assertSame(2, substr_count($html, 'Powered by'), 'The injected block is rendered in both menus.');
    $this->assertStringContainsString('has-sub', $html, 'The link opens the block.');
  }

}
