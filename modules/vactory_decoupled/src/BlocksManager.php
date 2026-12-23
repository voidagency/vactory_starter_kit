<?php

namespace Drupal\vactory_decoupled;

use Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException;
use Drupal\Component\Plugin\Exception\PluginNotFoundException;
use Drupal\Core\Block\BlockManagerInterface;
use Drupal\Core\Condition\ConditionAccessResolverTrait;
use Drupal\Core\Condition\ConditionPluginCollection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Executable\ExecutableManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\Theme\ThemeManagerInterface;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Condition\ConditionInterface;
use Drupal\node\Entity\Node;
use Drupal\vactory_core\CoreCompat;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;

/**
 * {@inheritdoc}
 */
class BlocksManager {

  use ConditionAccessResolverTrait;

  /**
   * Query parameter carrying the router response status to JSON:API.
   */
  const RESPONSE_STATUS_QUERY_PARAMETER = 'routerStatus';

  /**
   * Response statuses supported by the "response_status" condition.
   */
  const RESPONSE_STATUSES = [
    Response::HTTP_OK,
    Response::HTTP_FORBIDDEN,
    Response::HTTP_NOT_FOUND,
  ];

  /**
   * Drupal\Core\Block\BlockManagerInterface definition.
   *
   * @var \Drupal\Core\Block\BlockManagerInterface
   */
  protected $pluginManagerBlock;

  /**
   * Drupal\Core\Theme\ThemeManagerInterface definition.
   *
   * @var \Drupal\Core\Theme\ThemeManagerInterface
   */
  protected $themeManager;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The condition plugin manager.
   *
   * @var \Drupal\Core\Executable\ExecutableManagerInterface
   */
  protected $conditionPluginManager;

  /**
   * The JSON:API version generator of an entity.
   *
   * @var \Drupal\vactory_decoupled\JsonApiClient
   */
  protected $jsonApiClient;

  /**
   * Module handler service.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactory
   */
  protected $logger;

  /**
   * The block content storage.
   *
   * @var \Drupal\Core\Entity\EntityStorageInterface
   */
  protected $blockContentStorage;

  /**
   * The account proxy service.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $accountProxy;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * Cacheability of the visibility of the blocks of the last call.
   *
   * @var \Drupal\Core\Cache\CacheableMetadata
   */
  protected CacheableMetadata $visibilityCacheability;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    BlockManagerInterface $block_manager,
    ThemeManagerInterface $theme_manager,
    EntityTypeManagerInterface $entity_type_manager,
    ExecutableManagerInterface $condition_plugin_manager,
    JsonApiClient $json_api_client,
    ModuleHandlerInterface $moduleHandler,
    LoggerChannelFactory $logger,
    AccountProxyInterface $accountProxy,
    ?RequestStack $requestStack = NULL,
  ) {
    $this->pluginManagerBlock = $block_manager;
    $this->themeManager = $theme_manager;
    $this->entityTypeManager = $entity_type_manager;
    $this->blockContentStorage = $this->entityTypeManager->getStorage('block_content');
    $this->conditionPluginManager = $condition_plugin_manager;
    $this->jsonApiClient = $json_api_client;
    $this->moduleHandler = $moduleHandler;
    $this->logger = $logger;
    $this->accountProxy = $accountProxy;
    $this->requestStack = $requestStack ?? \Drupal::requestStack();
    $this->visibilityCacheability = new CacheableMetadata();
  }

  /**
   * Cacheability of the visibility of the blocks of the last getBlocksByNode().
   *
   * The visibility conditions of every block, shown or not, are included: a
   * block hidden for a role is shown to another one (Redmine #72850).
   *
   * @return \Drupal\Core\Cache\CacheableMetadata
   *   The cache contexts, tags and max-age of the visibility conditions.
   */
  public function getVisibilityCacheability(): CacheableMetadata {
    return $this->visibilityCacheability;
  }

  /**
   * Get blocks by node.
   */
  public function getBlocksByNode($nid, $filter = []) {
    $blocks = [];

    if (!$nid) {
      return $blocks;
    }

    try {
      $blocks = $this->getThemeBlocks();
      // Exclude Banner blocks.
      $banner_blocks = $this->blockContentStorage->loadByProperties(['type' => 'vactory_decoupled_banner']);
      if (!empty($banner_blocks)) {
        $banner_blocks_plugins = array_map(function ($banner_block) {
          return 'block_content:' . $banner_block->uuid();
        }, $banner_blocks);
        $filter['plugins'] = array_values($banner_blocks_plugins);
      }
      if (isset($filter['operator']) && isset($filter['plugins']) && !empty($filter['plugins'])) {
        // Apply filter if exist.
        $blocks = array_filter($blocks, function ($block) use ($filter) {
          if ($filter['operator'] === 'IN') {
            return isset($block['plugin']) && in_array($block['plugin'], $filter['plugins'], TRUE);
          }
          if ($filter['operator'] === 'NOT IN') {
            return isset($block['plugin']) && !in_array($block['plugin'], $filter['plugins'], TRUE);
          }
          return TRUE;
        });
      }
    }
    catch (InvalidPluginDefinitionException $e) {
    }
    catch (PluginNotFoundException $e) {
    }

    usort($blocks, function ($item1, $item2) {
      return (int) ($item1['weight'] <=> $item2['weight']);
    });

    return $this->getVisibleBlocks($blocks, $nid);
  }

  /**
   * Access control handler for the block.
   */
  protected function getVisibleBlocks($blocks, $nid) {
    $node = Node::load($nid);
    $path = '/node/' . $nid;
    $status = $this->getResponseStatus();
    $this->visibilityCacheability = new CacheableMetadata();
    $visible_blocks = [];
    foreach ($blocks as $block) {
      $conditions = [];
      foreach ($block['visibilityConditions'] as $condition_id => $condition) {
        if ($condition_id === 'decoupled_request_path') {
          $condition->setContextValue('path', $path);
        }
        elseif ($condition_id === 'response_status') {
          // Core evaluates the current (JSON:API) request status, which is
          // always 200 here, so evaluate against the router status instead.
          $status_codes = array_map('intval', $condition->getConfiguration()['status_codes'] ?? []);
          if (!empty($status_codes) && !in_array($status, $status_codes, TRUE)) {
            continue 2;
          }
          continue;
        }
        else {
          if (in_array($condition_id, ['entity_bundle:node', 'node_type'])) {
            $condition->setContextValue('node', $node);
          }
          else {
            if ($condition_id === 'user_role') {
              $condition->setContext('user', $this->currentUserContext($condition));
            }
          }
        }

        $conditions[$condition_id] = $condition;
      }
      $this->addVisibilityCacheability($conditions);

      if ($this->resolveConditions($conditions, 'and') !== FALSE) {
        unset($block['visibilityConditions']);
        $visible_blocks[] = $block;
      }
    }
    return $visible_blocks;
  }

  /**
   * The current user as the "user" context of a condition.
   *
   * The context carries the "user" cache context, which the user_role
   * condition reduces to "user.roles", as the context provider of core does.
   *
   * @see \Drupal\user\ContextProvider\CurrentUserContext
   * @see \Drupal\user\Plugin\Condition\UserRole::getCacheContexts()
   */
  protected function currentUserContext(ConditionInterface $condition): Context {
    $context = new Context($condition->getContextDefinition('user'), $this->accountProxy->getAccount());
    $context->addCacheableDependency((new CacheableMetadata())->setCacheContexts(['user']));
    return $context;
  }

  /**
   * Adds the cacheability of the visibility conditions of a block.
   *
   * @param \Drupal\Core\Condition\ConditionInterface[] $conditions
   *   The conditions of the block, their contexts set.
   */
  protected function addVisibilityCacheability(array $conditions): void {
    foreach ($conditions as $condition) {
      if ($condition instanceof CacheableDependencyInterface) {
        $this->visibilityCacheability->addCacheableDependency($condition);
      }
    }
  }

  /**
   * Response status resolved by the decoupled router.
   *
   * @see \Drupal\vactory_decoupled_router\Controller\PathTranslator::getEntityOutput()
   */
  protected function getResponseStatus() {
    $request = $this->requestStack->getCurrentRequest();
    $status = (int) ($request?->query->get(static::RESPONSE_STATUS_QUERY_PARAMETER) ?? Response::HTTP_OK);
    return in_array($status, static::RESPONSE_STATUSES, TRUE) ? $status : Response::HTTP_OK;
  }

  /**
   * Block objects list.
   *
   * The content of a block comes from a JSON:API sub-request that carries the
   * current page (route parameters, request): it is kept for the request and
   * the page it was computed for, not for the whole PHP request. Another
   * request (sub-request of the router, of a list) or another page computes
   * its own (Redmine #72452).
   */
  protected function getThemeBlocks() {
    $name = __CLASS__ . '_' . __METHOD__;
    $cache = &drupal_static($name);
    $request = $this->requestStack->getCurrentRequest();
    $theme = $this->themeManager->getActiveTheme()->getName();
    // Requests are keys of a weak map: a request that ended takes its blocks
    // away, and a new request never reuses them.
    if (!$cache instanceof \WeakMap) {
      $cache = new \WeakMap();
    }
    $holder = $request ?? $this;
    $key = $theme . '|' . serialize($request?->attributes->get('_raw_variables')?->all() ?? []);
    $per_request = $cache[$holder] ?? [];
    if (isset($per_request[$key])) {
      return $per_request[$key];
    }
    $per_request[$key] = $this->buildThemeBlocks($theme);
    $cache[$holder] = $per_request;
    return $per_request[$key];
  }

  /**
   * Builds the blocks of a theme, with their content.
   *
   * @param string $theme
   *   The theme name.
   *
   * @return array
   *   The blocks.
   */
  protected function buildThemeBlocks(string $theme): array {
    $blocksManager = $this->entityTypeManager->getStorage('block');
    $conditionPluginManager = $this->conditionPluginManager;
    $regions = CoreCompat::visibleRegions($theme);

    $blocks_list = [];
    foreach ($regions as $key => $region) {
      $region_blocks = $blocksManager->loadByProperties(
        [
          'theme' => $theme,
          'region' => $key,
          'status' => 1,
        ]
      );

      if (!empty($region_blocks)) {
        $region_blocks = (array) $region_blocks;
        $blocks_list = array_merge($blocks_list, $region_blocks);
      }
    }

    $blocks_list = array_filter($blocks_list, function ($block) {
      return (strpos($block->getPluginId(), 'block_content:') !== FALSE || strpos($block->getPluginId(), 'vactory_cross_content') !== FALSE);
    });

    return array_map(function ($block) use ($conditionPluginManager) {
      $visibility = $block->getVisibility();

      if (isset($visibility['request_path'])) {
        $visibility['decoupled_request_path'] = $visibility['request_path'];
        $visibility['decoupled_request_path']['id'] = 'decoupled_request_path';
        unset($visibility['request_path']);
      }

      $visibilityCollection = new ConditionPluginCollection($conditionPluginManager, $visibility);

      // Determine block classification to distinguish between blocks.
      $classification = 'default';
      $block_content = $this->getContent($block->getPluginId());
      $block_info = [
        'id' => $block->getOriginalId(),
        'label' => $block->label(),
        'region' => $block->getRegion(),
        'plugin' => $block->getPluginId(),
        'weight' => $block->getWeight(),
        'classification' => $classification,
        'content' => $block_content['block'] ?? '',
        // Read by the internal_blocks field, then removed from the block.
        'cacheability' => $this->contentCacheability($block_content['cache'] ?? []),
        'visibilityConditions' => $visibilityCollection,
        'classes' => $block->getThirdPartySetting('block_class', 'classes'),
        'body_classes' => $block->getThirdPartySetting('block_page_class', 'body_classes') ?? '',
        'html_classes' => $block->getThirdPartySetting('block_page_class', 'html_classes') ?? '',
        'container' => $block->getThirdPartySetting('vactory_field', 'block_container') ?? 'narrow_width',
        'container_spacing' => $block->getThirdPartySetting('vactory_field', 'container_spacing') ?? 'small_space',
      ];
      // Invoke internal block classification alter.
      $this->moduleHandler->invokeAll('internal_block_classification_alter', [
        &$classification,
        $block_info,
      ]);
      $block_info['classification'] = $classification;
      return $block_info;
    }, $blocks_list);
  }

  /**
   * Cacheability of the content of a block.
   *
   * @param array $cache
   *   The "cache" of getContent(): cache-tags, contexts, max-age.
   *
   * @return \Drupal\Core\Cache\CacheableMetadata
   *   The cacheability, empty for a block without content.
   */
  protected function contentCacheability(array $cache): CacheableMetadata {
    return (new CacheableMetadata())
      ->setCacheTags($cache['cache-tags'] ?? [])
      ->setCacheContexts($cache['contexts'] ?? [])
      ->setCacheMaxAge($cache['max-age'] ?? Cache::PERMANENT);
  }

  /**
   * Get block content.
   */
  protected function getContent(string $plugin) {
    $data = [];

    if (strpos($plugin, ':') !== FALSE) {
      [$plugin_type, $plugin_uuid] = explode(':', $plugin);
      if ($plugin_type === 'block_content') {
        $data = $this->getContentBlock($plugin_uuid);
      }
    }

    return $data;
  }

  /**
   * Content block entity.
   */
  private function getContentBlock(string $uuid) {
    $contentBlock = $this->blockContentStorage->loadByProperties(['uuid' => $uuid]);
    if (!empty($contentBlock)) {
      if (is_array($contentBlock)) {
        $contentBlock = reset($contentBlock);

        $blockCache = [
          'cache-tags' => $contentBlock->getCacheTags(),
          'max-age' => $contentBlock->getCacheMaxAge(),
          'contexts' => $contentBlock->getCacheContexts(),
        ];
        try {
          $filters = [
            "fields" => [
              "block_content--vactory_block_component" => "block_machine_name,field_dynamic_block_components",
            ],
          ];

          $response = $this->jsonApiClient->serializeIndividual($contentBlock, $filters);
          $response_cache_tags = $response['cache']['tags'] ?? [];
          $blockCache['cache-tags'] = Cache::mergeTags($blockCache['cache-tags'], $response_cache_tags);
          // The lists of the block are computed by the sub-request: its
          // contexts and max-age apply as well (Redmine #72279).
          $blockCache['contexts'] = Cache::mergeContexts($blockCache['contexts'], $response['cache']['contexts'] ?? []);
          $blockCache['max-age'] = Cache::mergeMaxAges($blockCache['max-age'], $response['cache']['max-age'] ?? Cache::PERMANENT);

          $client_data = json_decode($response['data'], TRUE);

          if (isset($client_data['data']['attributes']['field_dynamic_block_components'])) {
            $contentBlock = $client_data['data']['attributes']['field_dynamic_block_components'];
          }
        }
        catch (\Exception $e) {
          $this->logger->get('vactory_decoupled')
            ->error('Block @block_id not found', ['@block_id' => $uuid]);
        }
      }
      return [
        'block' => $contentBlock,
        'cache' => $blockCache,
      ];
    }

    return NULL;
  }

}
