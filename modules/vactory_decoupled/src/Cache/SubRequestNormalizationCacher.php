<?php

namespace Drupal\vactory_decoupled\Cache;

use Drupal\jsonapi\EventSubscriber\ResourceObjectNormalizationCacher;
use Drupal\jsonapi\JsonApiResource\ResourceObject;

/**
 * Caches a normalization of a sub-request with the contexts of its request.
 *
 * Core writes the normalizations when the main request ends: the cache
 * contexts (route, query arguments) are then resolved against the main
 * request. A normalization computed in a JSON:API sub-request (blocks, lists
 * of the dynamic fields, cross content) was stored under the values of the
 * main request, and never read again by the sub-request, which resolves them
 * against itself (Redmine #72667). The sub-request is put back on the request
 * stack while its normalizations are written.
 *
 * @see \Drupal\vactory_decoupled\JsonApiClient::handleSubRequest()
 */
class SubRequestNormalizationCacher extends ResourceObjectNormalizationCacher {

  /**
   * The sub-request of each normalization to write, by resource object.
   *
   * @var \Symfony\Component\HttpFoundation\Request[]
   */
  protected array $subRequests = [];

  /**
   * {@inheritdoc}
   */
  public function saveOnTerminate(ResourceObject $object, array $normalization_parts) {
    parent::saveOnTerminate($object, $normalization_parts);
    $key = static::objectKey($object);
    $current = $this->requestStack->getCurrentRequest();
    if ($current && $current !== $this->requestStack->getMainRequest()) {
      $this->subRequests[$key] = $current;
    }
    else {
      unset($this->subRequests[$key]);
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function set(ResourceObject $object, array $normalization_parts) {
    $request = $this->subRequests[static::objectKey($object)] ?? NULL;
    if (!$request) {
      parent::set($object, $normalization_parts);
      return;
    }
    $this->requestStack->push($request);
    try {
      parent::set($object, $normalization_parts);
    }
    finally {
      $this->requestStack->pop();
    }
  }

  /**
   * The key of a resource object in the normalizations to write.
   */
  protected static function objectKey(ResourceObject $object): string {
    return $object->getResourceType()->getTypeName() . ':' . $object->getId();
  }

}
