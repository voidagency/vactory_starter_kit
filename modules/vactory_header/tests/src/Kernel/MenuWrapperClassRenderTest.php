<?php

namespace Drupal\Tests\vactory_header\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Renders the menus of vactory_header for real (Redmine #71776).
 *
 * MenuWrapperClassTest checks the templates in an isolated Twig environment.
 * This test renders the blocks through the theme system of Drupal, with
 * simplify_menu, and reads the class in the HTML.
 *
 * @group vactory_header
 */
#[RunTestsInSeparateProcesses]
class MenuWrapperClassRenderTest extends KernelTestBase {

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
    // As "drush en vactory_header" on a site of the profile: with every
    // declared dependency (vactory_core and its Twig functions included).
    $this->setUpProfileSite();
    // Installed by the profile on every site, but not declared by
    // vactory_header (Redmine #71512): block_content (vactory_header_install)
    // and menu_manipulator (patch of the profile on simplify_menu).
    $this->installWithDependencies([
      'block_content',
      'menu_manipulator',
      'vactory_header',
    ]);
    foreach (['main', 'toolbox'] as $menu) {
      if (!Menu::load($menu)) {
        Menu::create(['id' => $menu, 'label' => $menu])->save();
      }
    }
  }

  /**
   * Adds a link to the main menu with the given attributes.
   */
  protected function addLink(string $title, array $attributes, array $values = []): MenuLinkContent {
    $link = MenuLinkContent::create($values + [
      'title' => $title,
      'link' => [
        'uri' => 'internal:/' . strtolower($title),
        'options' => ['attributes' => $attributes],
      ],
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
   * Data provider: the header variants whose templates read the attribute.
   */
  public static function variants(): array {
    return [
      // Plugin ID, and whether the variant renders the submenu.
      'variant 1' => ['vactory_header_block1', TRUE],
      'variant 3' => ['vactory_header_block3', TRUE],
      'variant 4' => ['vactory_header_block4', TRUE],
      'variant 5' => ['vactory_header_block5', FALSE],
    ];
  }

  /**
   * The class of a link reaches the HTML of the header.
   *
   * The attribute has its name since menu_link_attributes 1.10, on the top
   * level and in the submenu.
   *
   * The former name (wrapper_class) cannot be saved with menu_link_attributes
   * 1.10, which drops attribute names that are not valid HTML: a link only
   * has it in the database of a site not updated yet.
   *
   * @dataProvider variants
   */
  public function testWrapperClassIsRendered(string $plugin_id, bool $has_submenu): void {
    // Renamed by menu_link_attributes 1.10 ("drush updb").
    $parent = $this->addLink('Renamed', ['wrapper-class' => 'wc-renamed']);
    $this->addLink('Child', ['wrapper-class' => 'wc-child'], ['parent' => $parent->getPluginId()]);

    $html = $this->renderBlock($plugin_id);
    $this->assertStringContainsString('Renamed', $html, 'The menu is rendered.');
    $this->assertStringContainsString('wc-renamed', $html);
    if ($has_submenu) {
      $this->assertStringContainsString('Child', $html, 'The submenu is rendered.');
      $this->assertStringContainsString('wc-child', $html);
    }
    else {
      // Top level only: no class of a child to expect.
      $this->assertStringNotContainsString('wc-child', $html);
    }
  }

}
