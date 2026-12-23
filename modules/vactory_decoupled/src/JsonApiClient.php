<?php

namespace Drupal\vactory_decoupled;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\Cache;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Exception\RouteNotFoundException;

/**
 * Simplifies the process of generating a JSON:API.
 *
 * @api
 */
class JsonApiClient {

  /**
   * The HTTP kernel.
   *
   * @var \Symfony\Component\HttpKernel\HttpKernelInterface
   */
  protected $httpKernel;

  /**
   * The JSON:API Resource Type Repository.
   *
   * @var \Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface
   */
  protected $resourceTypeRepository;

  /**
   * A Session object.
   *
   * The session of the page, when it has one, is read at each sub-request.
   *
   * @var \Symfony\Component\HttpFoundation\Session\SessionInterface
   */
  protected $session;

  // phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat

  /**
   * The request when the client was built.
   *
   * @var \Symfony\Component\HttpFoundation\Request|null
   *
   * @deprecated in vactory_starter_kit:3.4.2 and is removed from
   *   vactory_starter_kit:3.5.0. The sub-requests read the page from the
   *   request stack when they are created (Redmine #73153); use
   *   $this->requestStack.
   * @see https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md
   */
  // phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
  protected $currentRequest;

  /**
   * Route match service.
   *
   * @var \Drupal\Core\Routing\RouteMatchInterface
   */
  protected $routeMatch;

  /**
   * Logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactory
   */
  protected $logger;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected RequestStack $requestStack;

  /**
   * EntityToJsonApi constructor.
   */
  public function __construct(
    HttpKernelInterface $http_kernel,
    ResourceTypeRepositoryInterface $resource_type_repository,
    SessionInterface $session,
    RequestStack $request_stack,
    RouteMatchInterface $routeMatch,
    LoggerChannelFactory $logger,
  ) {
    $this->httpKernel = $http_kernel;
    $this->resourceTypeRepository = $resource_type_repository;
    $this->requestStack = $request_stack;
    $this->currentRequest = $request_stack->getCurrentRequest();
    $this->session = $session;
    $this->routeMatch = $routeMatch;
    $this->logger = $logger;
  }

  /**
   * Returns a JSON:API collection through a sub-request.
   *
   * @param string $resource_name
   *   The JSON:API resource type name.
   * @param array $query
   *   The query parameters of the sub-request.
   *
   * @return array
   *   The raw JSON string ("data") and its cacheability ("cache").
   *
   * @throws \Exception
   */
  public function serialize($resource_name, array $query = []) {
    $jsonapi_url = $this->collectionUrl((string) $resource_name);
    if ($jsonapi_url === NULL) {
      // A resource disabled (JSON:API Extras) or removed: an empty collection
      // instead of an exception that breaks the whole page (Redmine #72275).
      return [
        'data' => Json::encode(['data' => []]),
        'cache' => [
          'tags' => ['jsonapi_resource_types'],
          'contexts' => [],
        ],
      ];
    }

    $response = $this->handleSubRequest($this->createSubRequest($jsonapi_url, $query));

    return [
      "data" => $response->getContent(),
      "cache" => [
        "tags" => explode(" ", (string) $response->headers->get('x-drupal-cache-tags')),
        "contexts" => explode(" ", (string) $response->headers->get('x-drupal-cache-contexts')),
      ],
    ];
  }

  /**
   * Returns the URL of a JSON:API collection, NULL when it has no route.
   *
   * @param string $resource_name
   *   The JSON:API resource type name.
   *
   * @return string|null
   *   The URL, or NULL (logged) for an unknown resource type or a resource
   *   without route.
   */
  protected function collectionUrl(string $resource_name): ?string {
    $resource_type = $this->resourceTypeRepository->getByTypeName($resource_name);
    if ($resource_type) {
      try {
        return Url::fromRoute(sprintf('jsonapi.%s.collection', $resource_type->getTypeName()))
          ->toString(TRUE)
          ->getGeneratedUrl();
      }
      catch (RouteNotFoundException $e) {
        // Logged below, as an unknown resource.
      }
    }
    $this->logger->get('vactory_decoupled')->warning('JSON:API collection "@resource" has no route: rendered empty.', [
      '@resource' => $resource_name,
    ]);
    return NULL;
  }

  /**
   * Returns a JSON:API individual resource through a sub-request.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to serialize.
   * @param array $query
   *   The query parameters of the sub-request.
   *
   * @return array
   *   The raw JSON string ("data") and its cacheability ("cache": tags,
   *   contexts, max-age).
   */
  public function serializeIndividual(EntityInterface $entity, array $query = []) {
    $resource_type = $this->resourceTypeRepository->get($entity->getEntityTypeId(), $entity->bundle());
    $route_name = sprintf('jsonapi.%s.individual', $resource_type->getTypeName());
    $jsonapi_url = Url::fromRoute($route_name, ['entity' => $entity->uuid()])
      ->toString(TRUE)
      ->getGeneratedUrl();

    $response = $this->handleSubRequest($this->createSubRequest($jsonapi_url, $query));
    $headers = $response->headers;

    return [
      "data" => $response->getContent(),
      "cache" => [
        "tags" => explode(" ", (string) $headers->get('x-drupal-cache-tags')),
        // An absent header gives no context, not an empty one.
        "contexts" => array_values(array_filter(explode(" ", (string) $headers->get('x-drupal-cache-contexts')))),
        // "0 (Uncacheable)", "-1 (Permanent)" or seconds.
        "max-age" => $headers->has('x-drupal-cache-max-age') ? (int) $headers->get('x-drupal-cache-max-age') : Cache::PERMANENT,
      ],
    ];
  }

  /**
   * Creates a JSON:API sub-request carrying the current page informations.
   *
   * @param string $jsonapi_url
   *   The JSON:API URL.
   * @param array $query
   *   The query parameters of the sub-request.
   *
   * @return \Symfony\Component\HttpFoundation\Request
   *   The sub-request.
   */
  protected function createSubRequest(string $jsonapi_url, array $query): Request {
    // The page: the main request now, not the one of the client's
    // construction, which a process serving several requests keeps
    // (Redmine #73153).
    $page = $this->requestStack->getMainRequest() ?? $this->requestStack->getCurrentRequest() ?? new Request();
    // Get current page informations and pass them through the next request.
    $params = $this->routeMatch->getParameters();
    if ($params) {
      $params_query = $page->query->all()["q"] ?? [];
      // Only an array "q" is passed on: a string (?q=abc) is dropped.
      $params_query = is_array($params_query) ? $params_query : [];
      if ($resource_type_param = $params->get('resource_type')) {
        $params_query["entity_bundle"] = $resource_type_param instanceof ResourceType ? $resource_type_param->getBundle() : $resource_type_param;
      }

      if ($entity_param = $params->get('entity')) {
        // Sending the uuid breaks and violates the JSON:API spec: send the id.
        $params_query["entity_id"] = $entity_param->id();
      }

      $query['q'] = $params_query;
    }

    $request = Request::create(
      $jsonapi_url,
      'GET',
      $query,
      $page->cookies->all(),
      [],
      $page->server->all()
    );
    $session = $page->hasPreviousSession() ? $page->getSession() : $this->session;
    if ($session) {
      $request->setSession($session);
    }

    // This is used to retrieve Cacheability Metadata from JSON:API.
    $request->headers->set("X-Internal-Cacheability-Debug", "true");
    if (Settings::get('log_jsonapi_generator_requests', FALSE)) {
      $this->logger->get('vactory_decoupled')->info('Request created: @url', ['@url' => urldecode($request->getUri())]);
    }

    return $request;
  }

  /**
   * Handles a JSON:API sub-request with the request on the request stack.
   *
   * Since Drupal 11, http_kernel.basic no longer pushes the request on
   * Drupal's request stack. Without it, the route and request_format cache
   * contexts read the main request, and every sub-request of a page shares
   * one Dynamic Page Cache entry: the first response is served for all.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The sub-request.
   *
   * @return \Symfony\Component\HttpFoundation\Response
   *   The response.
   */
  protected function handleSubRequest(Request $request): Response {
    $this->requestStack->push($request);
    try {
      return $this->httpKernel->handle($request, HttpKernelInterface::SUB_REQUEST);
    }
    finally {
      $this->requestStack->pop();
    }
  }

  /**
   * Return the requested entity as an structured array.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity to generate the JSON from.
   * @param string[] $includes
   *   The list of includes.
   *
   * @return array
   *   The JSON structure of the requested resource.
   *
   * @throws \Exception
   */
  public function normalize(EntityInterface $entity, array $includes = []) {
    return Json::decode($this->serialize($entity, $includes));
  }

}
