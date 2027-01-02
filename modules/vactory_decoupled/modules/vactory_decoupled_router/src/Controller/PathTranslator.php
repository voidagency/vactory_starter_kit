<?php

namespace Drupal\vactory_decoupled_router\Controller;

use Drupal\Core\Cache\CacheableJsonResponse;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\PageCache\ResponsePolicy\KillSwitch;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Url;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Matcher\UrlMatcher;
use Psr\Log\LoggerInterface;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Drupal\jsonapi\ResourceType\ResourceTypeRepository;
use Symfony\Component\Routing\RouteCollection;
use Drupal\redirect\Exception\RedirectLoopException;
use Drupal\redirect\RedirectRepository;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Drupal\vactory_decoupled\BlocksManager;
use Drupal\vactory_decoupled_router\PageRules;
use Drupal\vactory_decoupled_router\RouteInterface;

/**
 * Controller that receives the path to inspect.
 */
class PathTranslator extends ControllerBase {

  /**
   * Seconds a "not found" answer is kept in the caches (Redmine #71454).
   *
   * A path that becomes a page refreshes the answer at once, by its cache
   * tags: this duration does not delay a new page. It bounds the life of the
   * answers to paths that are not pages, requested in number by crawlers and
   * rarely twice: without it, each one would stay in the page cache until the
   * next edit of a page.
   */
  const NOT_FOUND_MAX_AGE = 300;

  /**
   * The response.
   *
   * @var \Drupal\Core\Cache\CacheableJsonResponse
   */
  private $response;

  /**
   * JSON:API resource type repository.
   *
   * @var \Drupal\jsonapi\ResourceType\ResourceTypeRepository
   */
  private $jsonapiResourceTypeRepository;

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * System routes.
   *
   * @var array|\Drupal\Core\Entity\EntityInterface[]
   */
  protected $systemRoutes = [];

  /**
   * Current langcode.
   *
   * @var string
   */
  protected $currentLangcode;

  /**
   * The entity repository service.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * The logger service.
   *
   * @var \Psr\Log\LoggerInterface
   */
  protected $logger;
  /**
   * The router service.
   *
   * @var \Symfony\Component\Routing\Matcher\UrlMatcherInterface
   */
  protected $router;

  /**
   * The redirect repository service.
   *
   * @var \Drupal\redirect\RedirectRepository
   */
  protected $redirectRepository;

  /**
   * The rules of the router: page entity types and alias variants.
   *
   * @var \Drupal\vactory_decoupled_router\PageRules|null
   */
  protected $pageRules;

  /**
   * The kill switch of the page cache.
   *
   * @var \Drupal\Core\PageCache\ResponsePolicy\KillSwitch|null
   */
  protected $pageCacheKillSwitch;

  /**
   * The route provider.
   *
   * @var \Drupal\Core\Routing\RouteProviderInterface|null
   */
  protected $routeProvider;

  /**
   * EventInfoController constructor.
   */
  public function __construct(
    LoggerInterface $logger,
    UrlMatcherInterface $router,
    ResourceTypeRepository $jsonapiResourceTypeRepository,
    EntityTypeManagerInterface $entityTypeManager,
    EntityRepositoryInterface $entityRepository,
    RedirectRepository $redirectRepository,
    ?PageRules $pageRules = NULL,
  ) {
    $this->logger = $logger;
    $this->router = $router;
    $this->jsonapiResourceTypeRepository = $jsonapiResourceTypeRepository;
    $this->entityTypeManager = $entityTypeManager;
    // A disabled system route serves no page: the router ignores it
    // (Redmine #73606).
    $this->systemRoutes = array_filter(
      $this->entityTypeManager->getStorage('vactory_route')->loadMultiple(),
      fn(RouteInterface $route): bool => $route->status(),
    );
    $this->currentLangcode = $this->languageManager()
      ->getCurrentLanguage()
      ->getId();
    $this->entityRepository = $entityRepository;
    $this->redirectRepository = $redirectRepository;
    $this->pageRules = $pageRules;
  }

  /**
   * Create function for dependency injection.
   */
  public static function create(ContainerInterface $container) {
    $instance = new static(
      $container->get('logger.channel.vactory_decoupled_router'),
      $container->get('router.no_access_checks'),
      $container->get('jsonapi.resource_type.repository'),
      $container->get('entity_type.manager'),
      $container->get('entity.repository'),
      $container->get('redirect.repository'),
      $container->get('vactory_decoupled_router.page_rules'),
    );
    // Set here, not in the constructor: it has enough parameters.
    $instance->pageCacheKillSwitch = $container->get('page_cache_kill_switch');
    $instance->routeProvider = $container->get('router.route_provider');
    return $instance;
  }

  /**
   * Responds with all the information about the path.
   */
  public function translate(Request $request) {
    $path = $this->getPathFromRequest($request);

    $error_match_info = $this->getErrorPageMatchInfo();

    // Assume a 200 from start.
    $this->response = new CacheableJsonResponse([], 200);
    $this->response->addCacheableDependency($this->baseCacheability($request));

    $output = [];
    $output['status'] = 200;

    // Honor redirects created via the core Redirect module BEFORE any route
    // matching. The redirect source (e.g. an old URL) usually has no Drupal
    // route, so $this->router->match() would throw and fall through to the 404
    // error_page. Resolving the redirect first lets editor-managed 301s win.
    $redirect = $this->findRedirect($path);
    $output = $redirect
      ? $this->redirectOutput($redirect, $path, $output)
      : $this->resolveOutput($request, $path, $output, $error_match_info);
    if ($output['status'] === 404) {
      $this->response->addCacheableDependency((new CacheableMetadata())->setCacheMaxAge(static::NOT_FOUND_MAX_AGE));
    }
    $this->response->headers->add(['Content-Type' => 'application/json']);
    $this->response->setData($output);

    return $this->response;
  }

  /**
   * Cacheability of every answer of the router (Redmine #72868).
   *
   * Any path can become a page, an alias, a redirect or a system route when
   * one is saved: the list tags of those are used, not only the tags of the
   * resolved entity. The answer depends on the query (path, preview), the
   * language, the permissions, and on whether the user is anonymous (login
   * redirect). It depends on the site URL too: the JSON:API URL is absolute,
   * and the base path is removed from the path; a front can call the back by
   * several hosts (Redmine #72868). The preview of a draft is never cached.
   */
  private function baseCacheability(Request $request): CacheableMetadata {
    $tags = [
      'redirect_list',
      'routes',
      'config:redirect.settings',
      'config:vactory_route_list',
      'config:vactory_decoupled_router.settings',
      'config:language.negotiation',
      'config:system.site',
    ];
    // The list tag of the aliases is "route_match", not "path_alias_list".
    foreach (['path_alias', ...$this->getPageRules()->getPageEntityTypes()] as $entity_type_id) {
      $definition = $this->entityTypeManager->getDefinition($entity_type_id, FALSE);
      $tags = array_merge($tags, $definition ? $definition->getListCacheTags() : []);
    }
    $cacheability = (new CacheableMetadata())
      ->setCacheTags(array_values(array_unique($tags)))
      ->setCacheContexts([
        'url.query_args',
        'url.site',
        'languages',
        'user.permissions',
        'user.roles:anonymous',
      ]);
    if ($request->query->has('preview')) {
      $cacheability->setCacheMaxAge(0);
      // The page cache ignores the max-age: only the kill switch keeps the
      // answer out of it.
      $this->getPageCacheKillSwitch()->trigger();
    }
    return $cacheability;
  }

  /**
   * The match info of the error page.
   *
   * Without the error page (system route missing, its path out of the router,
   * its node unpublished), no page can be answered: an HTTP 404, logged
   * (Redmine #71455).
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   */
  private function getErrorPageMatchInfo(): array {
    /** @var \Drupal\vactory_decoupled_router\Entity\Route|null $error_route */
    $error_route = $this->systemRoutes['error_page'] ?? NULL;
    try {
      $match_info = $error_route ? $this->router->match($error_route->getPath()) : NULL;
    }
    catch (RoutingException $e) {
      $match_info = NULL;
    }
    if ($match_info === NULL || !$this->findEntity($match_info)) {
      $this->logger->error('System route error_page is not found, or its page is not published. Create one at /admin/config/system/vactory_router');
      throw new NotFoundHttpException('The error page of the router is not found.');
    }
    return $match_info;
  }

  /**
   * The Redirect entity of the path, NULL without one or with a loop.
   *
   * A path in invalid UTF-8 has none. A loop of redirects is logged, as the
   * Redirect module does, and not followed (Redmine #71455).
   */
  private function findRedirect(string $path) {
    if (!mb_check_encoding($path, 'UTF-8')) {
      return NULL;
    }
    try {
      return $this->redirectRepository->findMatchingRedirect($path, [], $this->currentLangcode);
    }
    catch (RedirectLoopException $e) {
      $this->logger->warning('Redirect loop identified at %path for redirect %rid', [
        '%path' => $e->getPath(),
        '%rid' => $e->getRedirectId(),
      ]);
      return NULL;
    }
  }

  /**
   * Output of a path handled by a Redirect entity.
   */
  private function redirectOutput($redirect, string $path, array $output): array {
    $this->response->addCacheableDependency($redirect);
    $status_code = $redirect->getStatusCode();
    $output['status'] = $status_code;
    $output['redirect'][] = [
      'from' => $path,
      'to' => $redirect->getRedirectUrl()->toString(),
      'status' => $status_code,
    ];
    return $output;
  }

  /**
   * Output of a path resolved to an entity, an error page or a login redirect.
   *
   * @return array
   *   The output.
   */
  private function resolveOutput(Request $request, string $path, array $output, array $error_match_info): array {
    $info = NULL;
    $match_info = $this->matchPath($request, $path, $output, $error_match_info, $info);
    $preview = $request->query->get('preview') ?? FALSE;
    /** @var \Drupal\Core\Entity\EntityInterface $entity */
    // $info is set when the path is the alias of a Vactory system route.
    $entity = $this->findPageEntity($match_info, $preview, $path, $output, $info !== NULL);
    if (!$entity) {
      /** @var \Drupal\Core\Entity\EntityInterface $entity */
      $entity = $this->findEntity($error_match_info);
      $info = [
        '_route' => 'error_page',
      ];
      $output['status'] = 404;
    }

    $redirects_trace = [];
    if ($this->applyViewAccess($entity, $path, $output, $error_match_info, $info, $redirects_trace)) {
      // Only the way to the login page: neither the title, nor the IDs, nor
      // the alias of an entity this visitor may not view (Redmine #71454).
      $this->response->addCacheableDependency($entity);
      return $output;
    }

    $output = array_merge($this->getEntityOutput($entity, $output['status']), $output);

    if ($info) {
      $output['system'] = $info;
    }

    // Only for the node of the path itself ($info not set): the error page
    // and the node of a system route are not redirected to their alias.
    if (
      $info === NULL
      && $this->isFollowNodePathPattern($path)
      && $entity->getEntityTypeId() === 'node'
      && $entity->hasTranslation($this->currentLangcode)
    ) {
      // Get the translated entity.
      $trans_entity = $this->entityRepository->getTranslationFromContext($entity);

      // Generate the alias URL string.
      $alias = $trans_entity->toUrl()->toString();
      // Check if the alias exists and does not follow the node path pattern.
      if (!empty($alias) && !$this->isFollowNodePathPattern($alias)) {
        $redirects_trace[] = [
          'to' => $alias,
          'status' => 301,
          'from' => $path,
        ];
        $output['redirect'] = $redirects_trace;
      }
    }

    // Vactory system routes ($info set) are skipped: their paths (facets...)
    // share the node of the route.
    if ($info === NULL) {
      $output = $this->addAliasVariantRedirect($entity, $path, $output);
    }

    return $output;
  }

  /**
   * The published entity of the matched route, when it is a page.
   *
   * The entity type and the path are checked before the entity itself is
   * inspected: a type out of the list of page entity types, or a path that is
   * not the canonical address of the entity (edit form, revisions...), is
   * never loaded further and gives the same answer whatever the entity.
   *
   * @param array $match_info
   *   The router match info.
   * @param bool|string $preview
   *   Is preview mode.
   * @param string $path
   *   The requested path.
   * @param array $output
   *   The output; receives the message when there is no page.
   * @param bool $is_system_route
   *   TRUE when the route comes from the path of a Vactory system route, set
   *   by an administrator: only the requested paths have to be canonical.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when the error page has to be returned.
   */
  private function findPageEntity(array $match_info, $preview, string $path, array &$output, bool $is_system_route = FALSE): ?EntityInterface {
    $candidate = $this->getRouteEntity($match_info);
    $rules = $this->getPageRules();
    $is_page = $candidate
      && $rules->isPageEntityType($candidate->getEntityTypeId())
      && ($is_system_route || $rules->isCanonicalPath($candidate, $path))
      // The front reads the page from its JSON:API resource (Redmine #71455).
      && $this->hasJsonapiIndividualRoute($candidate);
    // A path that already gave the error page keeps its own message.
    $refused = $output['status'] === 200 && $candidate && !$is_page;
    if ($refused) {
      // Not logged: such paths are requested in number by crawlers.
      $output['message'] = "No decoupled page for $path";
      return NULL;
    }
    $entity = $this->findEntity($match_info, $preview);
    if (!$entity) {
      // Not logged: any visitor can request such paths (forms, files), and the
      // message is in the answer (Redmine #71454).
      $output['message'] = "A route has been found for $path , but it has no entity information!";
      // $this->response->setStatusCode(500);
    }
    return $entity;
  }

  /**
   * Adds a permanent redirect when the path is a variant of the node alias.
   *
   * The redirect status is the string '301', like the one of a Redirect
   * entity: this is what the front reads as permanent.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The resolved entity.
   * @param string $path
   *   The requested path.
   * @param array $output
   *   The output.
   *
   * @return array
   *   The output, with the redirect when there is one.
   *
   * @see \Drupal\vactory_decoupled_router\PageRules::getAliasRedirectTarget()
   */
  private function addAliasVariantRedirect(EntityInterface $entity, string $path, array $output): array {
    $is_candidate = $output['status'] === 200
      && empty($output['redirect'])
      && $entity->getEntityTypeId() === 'node';
    $target = $is_candidate
      ? $this->getPageRules()->getAliasRedirectTarget($entity, $path, $this->currentLangcode)
      : NULL;
    if ($target !== NULL) {
      $output['status'] = 301;
      $output['redirect'][] = [
        'to' => $target,
        'status' => '301',
        'from' => $path,
      ];
    }
    return $output;
  }

  /**
   * Whether the entity has an individual JSON:API resource.
   */
  private function hasJsonapiIndividualRoute(EntityInterface $entity): bool {
    $resource_type = $this->jsonapiResourceTypeRepository->get($entity->getEntityTypeId(), $entity->bundle());
    if (!$resource_type || $resource_type->isInternal()) {
      return FALSE;
    }
    $route_name = sprintf('jsonapi.%s.individual', $resource_type->getTypeName());
    $this->routeProvider ??= \Drupal::service('router.route_provider');
    return (bool) $this->routeProvider->getRoutesByNames([$route_name]);
  }

  /**
   * The rules of the router.
   */
  private function getPageRules(): PageRules {
    if (!$this->pageRules) {
      $this->pageRules = \Drupal::service('vactory_decoupled_router.page_rules');
    }
    return $this->pageRules;
  }

  /**
   * The kill switch of the page cache.
   *
   * Taken from the container when a subclass does not pass it.
   */
  private function getPageCacheKillSwitch(): KillSwitch {
    if (!$this->pageCacheKillSwitch) {
      $this->pageCacheKillSwitch = \Drupal::service('page_cache_kill_switch');
    }
    return $this->pageCacheKillSwitch;
  }

  /**
   * Matches the path as a Drupal route, then as a system route.
   *
   * When nothing matches, the error page route is used and $output and $info
   * describe the 404.
   */
  private function matchPath(Request $request, string $path, array &$output, array $error_match_info, &$info): array {
    $is_valid = mb_check_encoding($path, 'UTF-8');
    try {
      if (!$is_valid || !$this->getPageRules()->isSitePath($path)) {
        throw new ResourceNotFoundException("Not a path of the site: $path");
      }
      // Drupal routes.
      return $this->router->match($path);
    }
    catch (\Exception $exception) {
      try {
        if (!$is_valid) {
          throw new ResourceNotFoundException('Not a path in UTF-8.');
        }
        // System routes.
        $info = $this->getRouteFromRequest($request);
        return $this->router->match($info['path']);
      }
      catch (\Exception $e) {
        $info = [
          '_route' => 'error_page',
        ];
        $output['status'] = 404;
        // An invalid character is replaced: the answer is encoded in JSON.
        $output['message'] = 'No route found for ' . mb_scrub($path, 'UTF-8');
        return $error_match_info;
      }
    }
  }

  /**
   * Applies the view access of the entity to the output.
   *
   * An anonymous user is redirected to the login page; another user, or an
   * anonymous user without the account_login system route, gets the error
   * page with a 403.
   *
   * @return bool
   *   TRUE when the output is complete: only a redirect to the login page.
   */
  private function applyViewAccess(EntityInterface &$entity, string $path, array &$output, array $error_match_info, &$info, array &$redirects_trace): bool {
    // Every entity, a config entity of the page entity types too.
    $access = $entity->access('view', NULL, TRUE);
    // The answer depends on the view access of the entity.
    $this->response->addCacheableDependency($access);
    if ($access->isAllowed()) {
      return FALSE;
    }
    $login_route = $this->systemRoutes['account_login'] ?? NULL;
    if ($this->currentUser()->isAnonymous() && $login_route) {
      // Redirect the anonymous user to the login page in case.
      // they do not have access to the current page.
      $redirects_trace[] = [
        'to' => '/' . $this->currentLangcode . $login_route->getAlias(),
        'status' => 301,
        'from' => $path,
      ];
      $output['redirect'] = $redirects_trace;
      return TRUE;
    }
    if ($this->currentUser()->isAnonymous()) {
      $this->logger->error('System route account_login is not found. Create one at /admin/config/system/vactory_router');
    }
    $entity = $this->findEntity($error_match_info);
    $info = [
      '_route' => 'error_page',
    ];
    $output['status'] = 403;
    $output['message'] = "User is not allowed to view $path";
    return FALSE;
  }

  /**
   * Check if path follow the /node/nid pattern.
   */
  private function isFollowNodePathPattern($path) {
    // Define the pattern.
    $pattern = '/\/node\/\d+$/';

    // Check if the path matches the pattern.
    return preg_match($pattern, $path);
  }

  /**
   * Extract path from request.
   */
  private function getPathFromRequest(Request $request) {
    $path = $request->query->get('path');
    if (empty($path)) {
      throw new NotFoundHttpException('Unable to translate empty path. Please send a ?path query string parameter with your request.');
    }

    return $this->cleanSubdirInPath($path, $request);
  }

  /**
   * Return information about the entity.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity.
   * @param int $status
   *   The resolved response status. A 403/404 status is passed to the JSON:API
   *   individual URL so the blocks "Response status" visibility condition can
   *   be evaluated against it.
   */
  protected function getEntityOutput(EntityInterface $entity, $status = 200) {
    $entity_type_id = $entity->getEntityTypeId();
    // The label and the bundle of the entity are in the answer.
    $this->response?->addCacheableDependency($entity);
    $rt = $this->jsonapiResourceTypeRepository->get($entity_type_id, $entity->bundle());
    $type_name = $rt->getTypeName();
    $route_name = sprintf('jsonapi.%s.individual', $type_name);
    $options = ['absolute' => TRUE];
    if (in_array($status, [403, 404], TRUE)) {
      $options['query'][BlocksManager::RESPONSE_STATUS_QUERY_PARAMETER] = $status;
    }
    $parameters = [
      static::getEntityRouteParameterName($route_name, $entity_type_id) => $entity->uuid(),
    ];
    $individual = Url::fromRoute($route_name, $parameters, $options)->toString(TRUE);
    // The URL is absolute: its host is the one of the request (url.site
    // context), the public domain or an internal address of the front
    // (Redmine #72868).
    $this->response?->addCacheableDependency($individual);

    // The relative path of the same resource (Redmine #73584): the path of
    // the absolute URL, without its scheme nor host, so the answer does not
    // depend on the host of the request. The front prefixes it with its
    // DRUPAL_BASE_URL.
    $individual_url = $individual->getGeneratedUrl();
    $parts = parse_url($individual_url);
    $path = ($parts['path'] ?? '')
      . (isset($parts['query']) ? '?' . $parts['query'] : '')
      . (isset($parts['fragment']) ? '#' . $parts['fragment'] : '');

    $output = [
      'entity' => [
        'type' => $entity_type_id,
        'bundle' => $entity->bundle(),
        'label' => $entity->label(),
        'uuid' => $entity->uuid(),
        'id' => $entity->id() ?? NULL,
      ],
    ];

    $output['jsonapi'] = [
      'individual' => $individual_url,
      'path' => $path,
      'resourceName' => $type_name,
    ];

    // The absolute jsonapi.individual URL is deprecated (Redmine #73584):
    // the front reads the relative jsonapi.path, prefixed by its
    // DRUPAL_BASE_URL. It is removed in vactory_starter_kit:3.5.0.
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError
    @trigger_error('The absolute jsonapi.individual URL of the /api/router answer is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Use the relative jsonapi.path, prefixed by the front DRUPAL_BASE_URL. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md', E_USER_DEPRECATED);

    return $output;
  }

  /**
   * Removes the subdir prefix from the path.
   *
   * @param string $path
   *   The path that can contain the subdir prefix.
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request to extract the path prefix from.
   *
   * @return string
   *   The clean path.
   */
  protected function cleanSubdirInPath($path, Request $request) {
    // Remove any possible leading subdir information in case Drupal is
    // installed under http://example.com/d8/index.php
    $regexp = preg_quote($request->getBasePath(), '/');
    return preg_replace(sprintf('/^%s/', $regexp), '', $path);
  }

  /**
   * Match path against a collection of routes.
   *
   * @return array
   *   Route configuration or empty array
   */
  private function getRouteFromRequest(Request $request) {
    $path = $this->getPathFromRequest($request);

    $routes = new RouteCollection();

    foreach ($this->systemRoutes as $route) {
      $auxRoute = new Route($route->getAlias());
      $auxRoute->setOption("utf8", TRUE);
      $routes->add($route->id(), $auxRoute);
    }

    $context = new RequestContext();
    $context->fromRequest($request);
    $matcher = new UrlMatcher($routes, $context);

    $match_info = [];
    $data = $matcher->match($path);
    $match_info = [
      '_query' => $data,
      '_route' => $data['_route'],
    ];
    unset($match_info['_query']['_route']);
    $route = $this->systemRoutes[$match_info['_route']];
    $match_info['path'] = $route->getPath();
    $match_info['alias'] = $route->getAlias();
    $match_info['request_path'] = $path;

    return $match_info;
  }

  /**
   * Get the underlying entity and the type of ID param enhancer for the routes.
   *
   * @param array $match_info
   *   The router match info.
   * @param bool $preview
   *   Is preview mode.
   *
   * @return array
   *   The pair of \Drupal\Core\Entity\EntityInterface and bool with the
   *   underlying entity and the info weather or not it uses UUID for the param
   *   enhancement. It also returns the name of the parameter under which the
   *   entity lives in the route ('node' vs 'entity').
   */
  protected function findEntity(array $match_info, $preview = FALSE) {
    $entity = $this->getRouteEntity($match_info);

    // Do not return unpublished entity.
    if ($entity && !$this->isPublished($entity)) {
      // Entity is unpublished.
      $account = \Drupal::currentUser();
      // If not preview OR user cannot edit → return NULL.
      if (!$preview || !$entity->access('update', $account)) {
        $entity = NULL;
      }
    }

    return $entity;
  }

  /**
   * Whether the entity of a route is published.
   *
   * An entity type without status has no unpublished entity; the status of
   * a config entity is its own (Redmine #71455).
   */
  private function isPublished(EntityInterface $entity): bool {
    if ($entity instanceof ConfigEntityInterface) {
      return $entity->status();
    }
    $definition = $entity->getEntityType();
    $status = $definition->getKey('status') ?: $definition->getKey('published');
    if (!$status) {
      return $entity instanceof EntityPublishedInterface ? $entity->isPublished() : TRUE;
    }
    return (bool) $entity->get($status)->value;
  }

  /**
   * The entity of a matched route, whatever its status.
   *
   * @param array $match_info
   *   The router match info.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL when the route has none.
   */
  private function getRouteEntity(array $match_info): ?EntityInterface {
    $entity = $match_info['entity'] ?? NULL;
    if (!$entity instanceof EntityInterface) {
      // @todo $match_info[$entity_type_id] is broken for JSON API 2.x routes.
      // Now it will be $match_info[$entity_type_id] for core and
      // $match_info['entity'] for JSON API :-(.
      $entity_type_id = $this->findEntityTypeFromRoute($match_info[RouteObjectInterface::ROUTE_OBJECT]);
      $entity = empty($entity_type_id) ? NULL : $match_info[$entity_type_id] ?? NULL;
    }
    return $entity instanceof EntityInterface ? $entity : NULL;
  }

  /**
   * Computes the name of the entity route parameter for JSON API routes.
   *
   * @param string $route_name
   *   A JSON API route name.
   * @param string $entity_type_id
   *   The corresponding entity type ID.
   *
   * @return string
   *   Either 'entity' or $entity_type_id.
   *
   * @todo Remove this once decoupled_router requires jsonapi >= 8.x-2.0.
   */
  protected static function getEntityRouteParameterName($route_name, $entity_type_id) {
    static $first;

    if (!isset($first)) {
      $route_parameters = \Drupal::service('router.route_provider')
        ->getRouteByName($route_name)
        ->getOption('parameters');
      $first = isset($route_parameters['entity'])
        ? 'entity'
        : $entity_type_id;
      return $first;
    }

    return $first === 'entity'
      ? 'entity'
      : $entity_type_id;
  }

  /**
   * Extracts the entity type for the route parameters.
   *
   * If there are more than one parameter, this function will return the first
   * one.
   *
   * @param \Symfony\Component\Routing\Route $route
   *   The route.
   *
   * @return string|null
   *   The entity type ID or NULL if not found.
   */
  protected function findEntityTypeFromRoute(Route $route) {
    $parameters = (array) $route->getOption('parameters');
    // Find the entity type for the first parameter that has one.
    return array_reduce($parameters, function ($carry, $parameter) {
      if (!$carry && !empty($parameter['type'])) {
        $parts = explode(':', $parameter['type']);
        // We know that the parameter is for an entity if the type is set to
        // 'entity:<entity-type-id>'.
        if ($parts[0] === 'entity' && !empty($parts[1])) {
          $carry = $parts[1];
        }
      }
      return $carry;
    }, NULL);
  }

}
