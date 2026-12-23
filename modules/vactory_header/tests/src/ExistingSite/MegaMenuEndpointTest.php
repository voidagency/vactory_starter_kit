<?php

namespace Drupal\Tests\vactory_header\ExistingSite;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Menu\MenuTreeStorage;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\menu_link_content\Entity\MenuLinkContent;
use Drupal\system\Entity\Menu;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\MenusEndpointTrait;

/**
 * The mega-menu as the decoupled frontend reads it, from /_menus.
 *
 * Vactory_header adds the template injected in a link of the mega-menu
 * (field_injected_template, added to the menu links by the project) to the
 * answer of the menu endpoint of vactory_decoupled (Redmine #72281). The
 * whole answer is compared: links with and without template, and a static
 * link, with and without vactory_dynamic_field_default.
 *
 * The static link is added to the menu tree as a *.links.menu.yml declares
 * it (MenuLinkDefault): a test module in tests/modules is not found on an
 * existing site.
 *
 * @group vactory_header
 */
class MegaMenuEndpointTest extends VactoryExistingSiteBase {

  use MenusEndpointTrait;

  /**
   * Menu read by the hook.
   */
  protected const MENU = 'mega-menu';

  /**
   * Field of the menu links holding the injected template.
   */
  protected const FIELD = 'field_injected_template';

  /**
   * Plugin id of the static link.
   */
  protected const STATIC_LINK = 'vactory_header_72281_test.static';

  /**
   * Module whose presence decided, up to 3.4.0, whether the hook ran.
   */
  protected const DF_DEFAULT = 'vactory_dynamic_field_default';

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_header'];

  /**
   * Widget id of the injected template.
   *
   * @var string
   */
  protected string $widgetId;

  /**
   * Config entities created by the test, deleted in reverse order.
   *
   * @var \Drupal\Core\Config\Entity\ConfigEntityInterface[]
   */
  protected array $createdConfig = [];

  /**
   * Menu links created by the test.
   *
   * @var \Drupal\menu_link_content\Entity\MenuLinkContent[]
   */
  protected array $links = [];

  /**
   * Whether the test installed vactory_dynamic_field_default.
   *
   * @var bool
   */
  protected bool $dfDefaultInstalled = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!Menu::load(static::MENU)) {
      $this->createConfig(Menu::create(['id' => static::MENU, 'label' => 'Mega menu']));
    }
    // Menu links have a bundle per menu (menu_item_extras).
    if (!FieldStorageConfig::loadByName('menu_link_content', static::FIELD)) {
      $this->createConfig(FieldStorageConfig::create([
        'field_name' => static::FIELD,
        'entity_type' => 'menu_link_content',
        'type' => 'field_wysiwyg_dynamic',
      ]));
    }
    if (!FieldConfig::loadByName('menu_link_content', static::MENU, static::FIELD)) {
      $this->createConfig(FieldConfig::create([
        'field_name' => static::FIELD,
        'entity_type' => 'menu_link_content',
        'bundle' => static::MENU,
        'label' => 'Injected template',
      ]));
    }
    $this->widgetId = $this->createVolatileDf([
      'name' => 'Mega menu 72281',
      'multiple' => FALSE,
      'category' => 'Test',
      'enabled' => TRUE,
      'fields' => [
        'title' => ['type' => 'text', 'label' => 'Title'],
      ],
    ], 'vh-72281-' . strtolower($this->randomMachineName(6)));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ($this->links as $link) {
      $link->delete();
    }
    // A static link cannot be deleted through the menu link manager; the
    // tree storage service is private.
    (new MenuTreeStorage(
      \Drupal::database(),
      \Drupal::service('cache.menu'),
      \Drupal::service('cache_tags.invalidator'),
      'menu_tree'
    ))->delete(static::STATIC_LINK);
    // Deleting the last field of a storage deletes the storage: load again.
    foreach (array_reverse($this->createdConfig) as $entity) {
      \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId())
        ->load($entity->id())?->delete();
    }
    field_purge_batch(100);
    if ($this->dfDefaultInstalled) {
      \Drupal::service('module_installer')->uninstall([static::DF_DEFAULT]);
    }
    parent::tearDown();
  }

  /**
   * With vactory_dynamic_field_default: the template of content links.
   */
  public function testWithDynamicFieldDefault(): void {
    $this->requireDynamicFieldDefault(TRUE);
    $links = $this->addContentLinks();
    $content = $this->contentItemsWithTemplate($links);
    $this->assertSame($content, $this->megaMenuItems());

    // A static link: 200, sent as a plain link; content links unchanged.
    $this->addStaticLink();
    $this->assertSame([...$content, $this->staticItem()], $this->megaMenuItems());
  }

  /**
   * Without vactory_dynamic_field_default: the same answer.
   *
   * Up to 3.4.0 the hook ran only with vactory_dynamic_field_default.
   */
  public function testWithoutDynamicFieldDefault(): void {
    $this->requireDynamicFieldDefault(FALSE);
    $links = $this->addContentLinks();
    $content = $this->contentItemsWithTemplate($links);
    $this->assertSame($content, $this->megaMenuItems());

    $this->addStaticLink();
    $this->assertSame([...$content, $this->staticItem()], $this->megaMenuItems());
  }

  /**
   * The cacheability of the template reaches the answer (Redmine #72868).
   *
   * The answer of /_menus is cached: what the template shows (its contexts
   * and tags) is added to the $cacheability of hook_menu_api_alter().
   */
  public function testTemplateCacheabilityIsPassed(): void {
    $this->requireDynamicFieldDefault(TRUE);
    [$with] = $this->addContentLinks();
    $link = \Drupal::service('plugin.manager.menu.link')->createInstance($with->getPluginId());
    $item = [];
    $cacheability = new CacheableMetadata();
    vactory_header_menu_api_alter($item, $link, static::MENU, $cacheability);
    $this->assertArrayHasKey('injectedTemplate', $item);
    $this->assertContains('url.query_args:q', $cacheability->getCacheContexts());
  }

  /**
   * Installs vactory_dynamic_field_default, or skips if it cannot be absent.
   *
   * @param bool $enabled
   *   Whether the module must be enabled.
   */
  protected function requireDynamicFieldDefault(bool $enabled): void {
    $exists = \Drupal::moduleHandler()->moduleExists(static::DF_DEFAULT);
    if ($enabled && !$exists) {
      \Drupal::service('module_installer')->install([static::DF_DEFAULT]);
      $this->dfDefaultInstalled = TRUE;
    }
    if (!$enabled && $exists) {
      $this->markTestSkipped(static::DF_DEFAULT . ' is enabled on this site.');
    }
  }

  /**
   * Saves a config entity, deleted after the test.
   *
   * @param \Drupal\Core\Config\Entity\ConfigEntityInterface $entity
   *   The config entity.
   */
  protected function createConfig($entity): void {
    $entity->save();
    $this->createdConfig[] = $entity;
  }

  /**
   * Adds a menu_link_content link with a template, and one without.
   *
   * @return \Drupal\menu_link_content\Entity\MenuLinkContent[]
   *   The link with a template and the link without, in this order.
   */
  protected function addContentLinks(): array {
    $with = [
      'widget_id' => $this->widgetId,
      'widget_data' => json_encode([['title' => 'Injected']]),
    ];
    foreach (['With template' => $with, 'Without template' => NULL] as $title => $template) {
      $values = [
        'title' => $title,
        'link' => ['uri' => 'internal:/'],
        'menu_name' => static::MENU,
        'weight' => count($this->links) + 1,
      ];
      if ($template) {
        $values[static::FIELD] = $template;
      }
      $link = MenuLinkContent::create($values);
      $link->save();
      $this->links[] = $link;
    }
    return $this->links;
  }

  /**
   * Adds a static link (MenuLinkDefault) at the end of the mega-menu.
   */
  protected function addStaticLink(): void {
    \Drupal::service('plugin.manager.menu.link')->addDefinition(static::STATIC_LINK, [
      'title' => 'Static mega link',
      'route_name' => '<front>',
      'menu_name' => static::MENU,
      'provider' => 'vactory_header',
      'weight' => 10,
    ]);
  }

  /**
   * Expected item of a link, without data from the hook.
   */
  protected function plainItem(string $id, string $title): array {
    return [
      'id' => $id,
      'title' => $title,
      'options' => [],
      'url' => Url::fromRoute('<front>')->toString(),
    ];
  }

  /**
   * Expected items of the content links when the hook adds the template.
   *
   * The link without template gets FALSE: its empty field, processed.
   *
   * @param \Drupal\menu_link_content\Entity\MenuLinkContent[] $links
   *   The link with a template and the link without.
   */
  protected function contentItemsWithTemplate(array $links): array {
    $template = [
      'widget_id' => $this->widgetId,
      'widget_data' => json_encode([
        'auto_populate' => FALSE,
        'components' => [['title' => 'Injected', '_weight' => 1]],
        'template' => $this->widgetId,
      ]),
    ];
    return [
      $this->plainItem($links[0]->uuid(), 'With template') + ['injectedTemplate' => $template],
      $this->plainItem($links[1]->uuid(), 'Without template') + ['injectedTemplate' => FALSE],
    ];
  }

  /**
   * Expected item of the static link: no entity, no template.
   */
  protected function staticItem(): array {
    return $this->plainItem(static::STATIC_LINK, 'Static mega link');
  }

  /**
   * Requests the mega-menu and returns its items.
   */
  protected function megaMenuItems(): array {
    return $this->requestMenu(static::MENU)['items'];
  }

}
