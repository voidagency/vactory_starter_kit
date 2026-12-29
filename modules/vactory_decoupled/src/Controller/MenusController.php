<?php

namespace Drupal\vactory_decoupled\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\GeneratedUrl;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Menu\MenuLinkTreeInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Site\Settings;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\Url;
use Drupal\Core\Menu\MenuTreeParameters;
use Drupal\Core\Menu\MenuLinkInterface;
use Drupal\menu_link_content\MenuLinkContentInterface;
use Drupal\menu_link_content\Plugin\Menu\MenuLinkContent;
use Drupal\path_alias\AliasManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Menu controler.
 */
class MenusController extends ControllerBase {

  /**
   * A instance of the config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Menu link tree service.
   *
   * @var \Drupal\Core\Menu\MenuLinkTreeInterface
   */
  protected $menuLinkTree;

  /**
   * Entity repository service.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * Language manager service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Path alias manager service.
   *
   * @var \Drupal\path_alias\AliasManagerInterface
   */
  protected $pathAlias;

  /**
   * A list of menu items.
   *
   * @var array
   */
  protected $menuItems = [];

  /**
   * The maximum depth we want to return the tree.
   *
   * @var int
   */
  protected $maxDepth = 0;

  /**
   * The minimum depth we want to return the tree from.
   *
   * @var int
   */
  protected $minDepth = 1;

  /**
   * Cacheability of the answer.
   *
   * @var \Drupal\Core\Cache\CacheableMetadata
   */
  protected CacheableMetadata $cacheability;

  /**
   * The kill switch of the page cache.
   *
   * @var \Drupal\Core\PageCache\ResponsePolicy\KillSwitch|null
   */
  protected ?KillSwitch $pageCacheKillSwitch;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    MenuLinkTreeInterface $menuLinkTree,
    EntityRepositoryInterface $entityRepository,
    EntityTypeManagerInterface $entityTypeManager,
    AliasManagerInterface $pathAlias,
    LanguageManagerInterface $languageManager,
    ?KillSwitch $pageCacheKillSwitch = NULL,
  ) {
    $this->configFactory = $config_factory;
    $this->menuLinkTree = $menuLinkTree;
    $this->entityRepository = $entityRepository;
    $this->entityTypeManager = $entityTypeManager;
    $this->pathAlias = $pathAlias;
    $this->languageManager = $languageManager;
    $this->cacheability = new CacheableMetadata();
    $this->pageCacheKillSwitch = $pageCacheKillSwitch;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('menu.link_tree'),
      $container->get('entity.repository'),
      $container->get('entity_type.manager'),
      $container->get('path_alias.manager'),
      $container->get('language_manager'),
      $container->get('page_cache_kill_switch'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function index(Request $request) {
    $menu_name = $request->query->get('menu_name');
    if (empty($menu_name)) {
      throw new NotFoundHttpException('Unable to work with empty menu_name. Please send a ?menu_name query string parameter with your request.');
    }
    if (!$this->isStorableMenuName($menu_name)) {
      return $this->unknownMenuResponse();
    }
    // Setup variables.
    $this->setup($request);
    $this->cacheability = $this->baseCacheability($menu_name);

    // Create the parameters.
    $parameters = new MenuTreeParameters();
    $parameters->onlyEnabledLinks();

    if (!empty($this->maxDepth)) {
      $parameters->setMaxDepth($this->maxDepth);
    }

    if (!empty($this->minDepth)) {
      $parameters->setMinDepth($this->minDepth);
    }

    // Load the tree based on this set of parameters.
    $menu_tree = $this->menuLinkTree;
    $tree = $menu_tree->load($menu_name, $parameters);

    // Return if the menu does not exist or has no entries.
    if (empty($tree) && !$this->entityTypeManager->getStorage('menu')->load($menu_name)) {
      return $this->unknownMenuResponse();
    }
    if (empty($tree)) {
      return $this->response([
        'items' => [],
        'json' => json_encode([]),
      ]);
    }

    // Transform the tree using the manipulators you want.
    $manipulators = [
      // Use the default sorting of menu links.
      ['callable' => 'menu.default_tree_manipulators:generateIndexAndSort'],
      // Only show links that are accessible for the current user. The "ac"
      // query parameter is ignored (Redmine #71439).
      ['callable' => 'menu.default_tree_manipulators:checkAccess'],
    ];

    $tree = $menu_tree->transform($tree, $manipulators);

    // Finally, build a renderable array from the transformed tree.
    $menu = $menu_tree->build($tree);
    // Access results and links of the whole tree, hidden links included.
    $this->cacheability->addCacheableDependency(CacheableMetadata::createFromRenderArray($menu));

    // Return if the menu has no entries.
    if (empty($menu['#items'])) {
      return $this->response([
        'items' => [],
        'json' => json_encode([]),
      ]);
    }

    $this->getMenuItems($menu['#items'], $this->menuItems);

    $data = [
      'items' => array_values($this->menuItems),
      'json' => json_encode(array_values($this->menuItems)),
    ];

    return $this->response($data);
  }

  /**
   * Whether a menu name can be stored in the menu tree.
   *
   * The menu tree holds names of printable ASCII characters, 32 at most: a
   * longer name or another character is no menu, and is not looked up (the
   * database refuses to compare a name that is not ASCII with the column).
   */
  protected function isStorableMenuName(string $menu_name): bool {
    return strlen($menu_name) <= 32 && preg_match('/^[\x21-\x7E]+$/', $menu_name);
  }

  /**
   * Answer for a name without a menu: an empty list, as for an empty menu.
   *
   * Not cached: a cache entry per requested name would let the cache grow
   * with names that are not menus.
   */
  protected function unknownMenuResponse(): CacheableJsonResponse {
    ($this->pageCacheKillSwitch ?? \Drupal::service('page_cache_kill_switch'))->trigger();
    $response = new CacheableJsonResponse([
      'items' => [],
      'json' => json_encode([]),
    ]);
    $response->getCacheableMetadata()->setCacheMaxAge(0);
    return $response;
  }

  /**
   * Cacheability of every answer of a menu (Redmine #72868).
   *
   * A saved link invalidates the tag of its menu. The URLs depend on the
   * aliases, on the front page and on the language; the query parameters
   * choose the menu and its depth. The list tag of the aliases is
   * "route_match", read from their entity type (Redmine #73224).
   */
  protected function baseCacheability(string $menu_name): CacheableMetadata {
    $alias_tags = $this->entityTypeManager->getDefinition('path_alias', FALSE)?->getListCacheTags() ?? [];
    return (new CacheableMetadata())
      ->setCacheTags([
        'config:system.menu.' . $menu_name,
        'config:system.site',
        ...$alias_tags,
        'locale',
      ])
      ->setCacheContexts([
        'url.query_args:menu_name',
        'url.query_args:max_depth',
        'url.query_args:min_depth',
        'languages',
        'user.permissions',
      ]);
  }

  /**
   * The JSON answer, cacheable unless a hook_menu_api_alter() prevents it.
   *
   * An implementation of hook_menu_api_alter() without the $cacheability
   * parameter may add data that changes without the menu (a processed
   * dynamic field, for instance): the answer stays uncacheable, as before.
   */
  protected function response(array $data): CacheableJsonResponse {
    if ($this->hasLegacyMenuApiAlter()) {
      $this->cacheability->setCacheMaxAge(0);
      // The page cache ignores the max-age: only the kill switch keeps the
      // answer out of it.
      // Taken from the container when a subclass does not pass it.
      ($this->pageCacheKillSwitch ?? \Drupal::service('page_cache_kill_switch'))->trigger();
    }
    $response = new CacheableJsonResponse($data);
    $response->addCacheableDependency($this->cacheability);
    return $response;
  }

  /**
   * Whether an implementation of hook_menu_api_alter() has no $cacheability.
   *
   * Such an implementation is deprecated: the answer stays uncacheable until
   * vactory_starter_kit:4.0.0, then it is cached whatever the implementations.
   */
  protected function hasLegacyMenuApiAlter(): bool {
    $legacy = [];
    $this->moduleHandler()->invokeAllWith('menu_api_alter', function (callable $hook, string $module) use (&$legacy) {
      if (static::hookParameterCount($hook) < 4) {
        $legacy[] = $module;
      }
    });
    if ($legacy) {
      $message = implode(', ', $legacy) . ': implementing hook_menu_api_alter() without the $cacheability parameter is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. Add the $cacheability parameter and the cacheability of the added data: until then the menus endpoint is not cached. See https://github.com/voidagency/vactory_starter_kit/pull/1204';
      @trigger_error($message, E_USER_DEPRECATED);
    }
    return (bool) $legacy;
  }

  /**
   * Generate the menu tree we can use in JSON.
   *
   * @param array $tree
   *   The menu tree.
   * @param array $items
   *   The already created items.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  protected function getMenuItems(array $tree, array &$items = []) {
    // Loop through the menu items.
    $site_config = \Drupal::config('system.site');
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    foreach ($tree as $item_value) {
      /** @var \Drupal\Core\Menu\MenuLinkInterface $org_link*/
      $org_link = $item_value['original_link'];
      // Only menu_link_content links have an entity. Static links (core
      // user.logout, MenuLinkDefault from *.links.menu.yml) are sent as plain
      // links (Redmine #72268).
      $menu_entity = $org_link instanceof MenuLinkContent ? $org_link->getEntity() : NULL;
      if ($menu_entity && ($menu_entity->get('hide_menu_item')->value ?? FALSE)) {
        continue;
      }
      $decoupled_link_url = $this->getDecoupledLinkUrl($menu_entity);

      $newValue = $this->getElementValue($org_link);

      if (!empty($decoupled_link_url)) {
        // Use translated link when exists.
        $newValue['url'] = $decoupled_link_url;
      }

      if (Settings::get('MENU_USE_HP_ALIAS', FALSE)) {
        $alias = $this->getHomepageAlias($item_value, $site_config, $langcode);
        if ($alias !== NULL) {
          $newValue['url'] = ($newValue['url'] ?? '') . $alias;
        }
      }

      if (!empty($item_value['below'])) {
        $newValue['below'] = [];
        $this->getMenuItems($item_value['below'], $newValue['below']);
      }

      $items[] = $newValue;
    }
  }

  /**
   * Returns the alias of the homepage when the menu item links to it.
   *
   * @param array $item_value
   *   The menu tree element.
   * @param \Drupal\Core\Config\ImmutableConfig $site_config
   *   The system.site config.
   * @param string $langcode
   *   The current language.
   *
   * @return string|null
   *   The alias of the homepage node, NULL when the item links elsewhere.
   */
  protected function getHomepageAlias(array $item_value, ImmutableConfig $site_config, string $langcode): ?string {
    $url = $item_value['url'] ?? NULL;
    $params = $url instanceof Url && $url->isRouted() ? $url->getRouteParameters() : [];
    $nid = $params['node'] ?? NULL;
    if (!$nid || $nid !== $this->getHomepageNid($site_config)) {
      return NULL;
    }
    return $this->pathAlias->getAliasByPath("/node/{$nid}", $langcode);
  }

  /**
   * Returns the URL of the decoupled link of a menu_link_content entity.
   *
   * @param \Drupal\menu_link_content\MenuLinkContentInterface|null $menu_entity
   *   The entity of the link, NULL for a static link.
   *
   * @return string
   *   The URL, or an empty string when the link has no decoupled link.
   */
  protected function getDecoupledLinkUrl(?MenuLinkContentInterface $menu_entity): string {
    $decoupled_link = $menu_entity?->get('decoupled_link')->uri;
    if (empty($decoupled_link)) {
      return '';
    }
    $generated = Url::fromUri($decoupled_link)->toString(TRUE);
    $this->addUrlCacheability($generated);
    return $generated->getGeneratedUrl();
  }

  /**
   * Get HP nid.
   */
  protected function getHomepageNid($site_config) {
    // Get the front page node from the site configuration.
    $frontpage_path = $site_config->get('page.front');
    if (preg_match_all('#^/node/(\d+)$#', $frontpage_path, $match)) {
      return $match[1][0] ?? NULL;
    }
    $nodes = $this->entityTypeManager->getStorage('node')
      ->loadByProperties([
        'path' => $frontpage_path,
      ]);
    if (!empty($nodes)) {
      $node = reset($nodes);
      return $node->id();
    }
    return NULL;
  }

  /**
   * Generate the menu element value.
   *
   * @param \Drupal\Core\Menu\MenuLinkInterface $link
   *   The link from the menu.
   *
   * @return array
   *   Menu as array.
   */
  protected function getElementValue(MenuLinkInterface $link) {
    $siteConfig = $this->configFactory->get('system.site');
    $front_uri = $siteConfig->get('page.front');
    $returnArray = [];

    // Uuid of a menu_link_content link, whole plugin id of a static link,
    // derivative included (views_view:views.content.page_1).
    $uuid = $link instanceof MenuLinkContent ? $link->getDerivativeId() : $link->getPluginId();

    // Id.
    $returnArray['id'] = $uuid;

    // Title.
    $returnArray['title'] = $link->getTitle();

    // Options.
    $returnArray['options'] = $this->withLegacyAttributeNames($link->getOptions());

    // URL.
    $url_object = $link->getUrlObject();
    $url = $url_object->toString();
    $this->addUrlCacheability($url_object->toString(TRUE));
    $homepage_url = Url::fromUserInput($front_uri)->toString();

    // Handle homepage.
    if ($homepage_url === $url) {
      $url = Url::fromRoute('<front>')->toString();
    }

    $url = str_replace('/backend', '', $url);

    $returnArray['url'] = $url;

    $menu_link_name = $link->getMenuName();
    // As ModuleHandler::alter(), which passes two context arguments only:
    // the cacheability of the answer is the fourth one (Redmine #72868).
    $cacheability = $this->cacheability;
    $this->moduleHandler()->invokeAllWith('menu_api_alter', function (callable $hook) use (&$returnArray, $link, $menu_link_name, $cacheability) {
      $hook($returnArray, $link, $menu_link_name, $cacheability);
    });

    return $returnArray;
  }

  /**
   * Number of parameters of a hook implementation.
   *
   * A procedural implementation can be called through an object with a
   * magic __call() (Drupal 11.1): its function is reflected then.
   */
  protected static function hookParameterCount(callable $hook): int {
    if (is_array($hook) && !method_exists($hook[0], $hook[1]) && function_exists($hook[1])) {
      $hook = $hook[1];
    }
    $reflection = is_array($hook)
      ? new \ReflectionMethod($hook[0], $hook[1])
      : new \ReflectionFunction(\Closure::fromCallable($hook));
    return $reflection->getNumberOfParameters();
  }

  /**
   * Adds the cacheability of a generated URL to the answer.
   *
   * The URL sent is generated without placeholders, as before: a URL with a
   * placeholder (CSRF token of the session) varies by session.
   */
  protected function addUrlCacheability(GeneratedUrl $generated): void {
    $this->cacheability->addCacheableDependency($generated);
    if (!empty($generated->getAttachments()['placeholders'])) {
      $this->cacheability->addCacheContexts(['session']);
    }
  }

  /**
   * Adds the former name of the attributes renamed by menu_link_attributes.
   *
   * The 1.10 release of menu_link_attributes renames, on every existing
   * link, the attributes whose name has "_" (wrapper_class becomes
   * wrapper-class). A front that still reads the former name would get
   * nothing. Each attribute with "-" is also sent under its former name,
   * unless the link has a value for that name, or it is an aria-* or data-*
   * attribute. Kept for the backward compatibility of the fronts, with no
   * planned removal (decision of 2026-12-16): fronts may read either name;
   * new code should read the name with "-".
   *
   * @param array $options
   *   The options of the menu link.
   *
   * @return array
   *   The options, with the former names added to the attributes.
   */
  protected function withLegacyAttributeNames(array $options): array {
    if (empty($options['attributes']) || !is_array($options['attributes'])) {
      return $options;
    }
    foreach ($options['attributes'] as $name => $value) {
      // HTML attributes that have a "-" in their own name (aria-label,
      // data-*) were never renamed: a front that copies every attribute on
      // the element must not get them twice.
      if (!is_string($name) || !str_contains($name, '-')
        || str_starts_with($name, 'aria-') || str_starts_with($name, 'data-')) {
        continue;
      }
      $legacy = str_replace('-', '_', $name);
      if (!array_key_exists($legacy, $options['attributes'])) {
        $options['attributes'][$legacy] = $value;
      }
    }
    return $options;
  }

  /**
   * This function is used to generate some variables we need to use.
   *
   * These variables are available in the url.
   */
  private function setup($request) {
    // Get and set the max depth if available.
    $max = $request->get('max_depth');
    if (!empty($max)) {
      $this->maxDepth = $max;
    }

    // Get and set the min depth if available.
    $min = $request->get('min_depth');
    if (!empty($min)) {
      $this->minDepth = $min;
    }
  }

}
