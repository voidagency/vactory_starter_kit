<?php

namespace Drupal\vactory_decoupled\Plugin\Field;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\FieldItemList;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\TypedData\ComputedItemListTrait;
use Drupal\Core\TypedData\TraversableTypedDataInterface;

/**
 * Metatags per node.
 */
class InternalNodeMetatagsFieldItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * Entity repository service.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * Meta tag manager service.
   *
   * @var \Drupal\metatag\MetatagManagerInterface
   */
  protected $metatagManager;

  /**
   * Module handler service.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Vactory decoupled helper service.
   *
   * @var \Drupal\vactory_decoupled\VactoryDecoupledHelper
   */
  protected $vactoryDecoupledHelper;

  /**
   * Alias manager service.
   *
   * @var \Drupal\path_alias\AliasManagerInterface
   */
  protected $aliasManager;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Current request.
   *
   * @var \Symfony\Component\HttpFoundation\Request
   */
  protected $request;

  /**
   * Cacheability.
   *
   * @var \Drupal\Core\Cache\CacheableMetadata
   */
  protected ?CacheableMetadata $cacheMetadata = NULL;

  /**
   * Create instance.
   */
  public static function createInstance($definition, $name = NULL, ?TraversableTypedDataInterface $parent = NULL) {
    $instance = parent::createInstance($definition, $name, $parent);
    $container = \Drupal::getContainer();
    $instance->entityRepository = $container->get('entity.repository');
    $instance->metatagManager = $container->get('metatag.manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->aliasManager = $container->get('path_alias.manager');
    $instance->configFactory = $container->get('config.factory');
    $instance->vactoryDecoupledHelper = $container->get('vactory_decoupled.helper');
    $instance->request = $container->get('request_stack')->getCurrentRequest();
    $instance->cacheMetadata = new CacheableMetadata();
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function computeValue() {
    /** @var \Drupal\node\Entity\Node $entity */
    $entity = $this->getEntity();
    $entity_type = $entity->getEntityTypeId();

    if (!in_array($entity_type, ['node'])) {
      return;
    }

    if ($entity->isNew()) {
      return;
    }

    $entity = $this->entityRepository->getTranslationFromContext($entity);

    $metatags = $this->vactoryDecoupledHelper->metatagGetDefaultTags($entity);

    $tags_from_entity = $this->metatagManager->tagsFromEntity($entity);

    foreach ($tags_from_entity as $tag => $data) {
      $metatags[$tag] = $data;
    }

    $context = [
      'entity' => $entity,
    ];

    $this->moduleHandler->alter('metatags', $metatags, $context);

    $tags = $this->metatagManager->generateRawElements($metatags, $entity);
    $normalized_tags = [];
    $host = $this->request->getSchemeAndHttpHost();
    $query = $this->request->query->all()["q"] ?? [];
    $query = is_array($query) ? $query : [];
    $frontend_url = Settings::get('BASE_FRONTEND_URL', 'frontend_url');
    $media_url = Settings::get('BASE_MEDIA_URL', 'media_url');
    $site_config = $this->configFactory->get('system.site');
    $front_page = $site_config->get('page.front');
    // The URLs of the tags carry the alias of the translation served, which
    // may be a fallback when the current language has no translation.
    $front_page_alias = $this->aliasManager->getAliasByPath($front_page, $entity->language()->getId());
    foreach ($tags as $key => &$tag) {
      foreach ($tag['#attributes'] as $attribute => &$value) {
        $concerned_attr = in_array($attribute, ['href', 'content']);
        $is_url = UrlHelper::isValid($value, TRUE);
        $is_internal_url = str_starts_with($value, $host);
        if ($concerned_attr && $is_url && $is_internal_url) {
          $url_pieces = explode('/', $value);
          $last_piece = array_pop($url_pieces) ?? '';
          $is_file = str_contains($last_piece, '.');
          $replacement = $is_file ? $media_url : $frontend_url;
          $value = $this->stripFrontPath($value, $host, $front_page, $front_page_alias);
          $value = $key == 'canonical_url' ? $value : str_replace($host, $replacement, $value);
        }
        if ($key == 'canonical_url' && !empty($query) && $attribute == 'href') {
          $value = $value . '?' . http_build_query($query);
        }
      }
      $normalized_tags[] = [
        'id' => $key,
        'tag' => $tag['#tag'],
        'attributes' => $tag['#attributes'],
      ];
    }

    $this->cacheMetadata->addCacheContexts(['url.query_args:q']);
    $this->list[0] = $this->createItem(0, $normalized_tags);
  }

  /**
   * Maps the paths of the front page to what is left of them in metatags.
   *
   * The internal path of the front page and its alias, alone or after a
   * language prefix of the URL negotiation, are reduced to that prefix (to
   * nothing without one). Other paths are not listed.
   *
   * @param string|null $front_page
   *   Internal path of the front page (system.site:page.front).
   * @param string|null $front_page_alias
   *   Alias of the front page.
   *
   * @return string[]
   *   What is left of each path, keyed by path.
   */
  private function frontPaths(?string $front_page, ?string $front_page_alias): array {
    $negotiation = $this->configFactory->get('language.negotiation');
    // Without the language module, or with languages negotiated by domain,
    // URLs have no language prefix.
    $prefixes = ($negotiation->get('url.source') ?? 'path_prefix') === 'path_prefix'
      ? array_filter($negotiation->get('url.prefixes') ?? [])
      : [];
    $front_paths = [];
    foreach (array_unique([$front_page, $front_page_alias]) as $path) {
      // A front page at "/" would match every URL.
      if ($path === NULL || $path === '' || $path === '/') {
        continue;
      }
      $front_paths[$path] = '';
      foreach ($prefixes as $prefix) {
        $front_paths['/' . $prefix . $path] = '/' . $prefix;
      }
    }
    return $front_paths;
  }

  /**
   * Reduces a URL of the front page to its language prefix.
   *
   * Only a URL whose whole path (after the base path, with an optional
   * trailing slash) is a path of the front page changes; its query string and
   * fragment are kept. Before Redmine #73011 the front page path and alias
   * were removed anywhere in every URL: /fr/accueil-des-patients became
   * /fr-des-patients when the front page alias was /accueil.
   *
   * @param string $value
   *   Absolute URL starting with the backend host.
   * @param string $host
   *   Scheme and host of the backend.
   * @param string|null $front_page
   *   Internal path of the front page (system.site:page.front).
   * @param string|null $front_page_alias
   *   Alias of the front page.
   *
   * @return string
   *   The URL, reduced when it is the front page.
   */
  private function stripFrontPath(string $value, string $host, ?string $front_page, ?string $front_page_alias): string {
    $front_paths = $this->frontPaths($front_page, $front_page_alias);
    $base = $host . $this->request->getBasePath();
    if (!$front_paths || !str_starts_with($value, $base . '/')) {
      return $value;
    }
    $rest = substr($value, strlen($base));
    $path = preg_split('/[?#]/', $rest, 2)[0];
    if (str_ends_with($path, '/')) {
      $path = substr($path, 0, -1);
    }
    // Aliases are stored decoded, URLs are encoded.
    $decoded = rawurldecode($path);
    if (!isset($front_paths[$decoded])) {
      return $value;
    }
    return $base . $front_paths[$decoded] . substr($rest, strlen($path));
  }

  /**
   * {@inheritdoc}
   */
  public function access($operation = 'view', ?AccountInterface $account = NULL, $return_as_object = FALSE) {
    $access = parent::access($operation, $account, TRUE);
    if ($return_as_object) {
      $this->ensureComputedValue();
      \assert($this->cacheMetadata instanceof CacheableMetadata);
      $access->addCacheableDependency($this->cacheMetadata);

      return $access;
    }

    return $access->isAllowed();
  }

}
