<?php

/**
 * @file
 * Hooks specific to the Vactory decoupled cross content module.
 */

use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\node\NodeInterface;

/**
 * Alter the query of the cross content nodes of a node.
 *
 * Invoked when the json_api_cross_content field lists the nodes by terms:
 * the nodes sharing the terms of the node (taxonomy field of the content
 * type), or the nodes with the terms set on the content type. Invoked once
 * for the nodes with the terms, then once more when they are fewer than the
 * limit, for the nodes that complete the list ($context['completion']).
 * Not invoked for the related contents chosen on the node
 * (field_contenu_lie), nor without a node to relate to.
 *
 * The query already has the conditions on the bundles, the language, the
 * published status and the node itself, and its range; the conditions on the
 * terms are added after the hook. The node ids it returns filter the JSON:API
 * collection of the field: a sort changes which nodes are kept, not their
 * order in the collection.
 *
 * @param \Drupal\Core\Entity\Query\QueryInterface $query
 *   The entity query of the nodes, before its execution.
 * @param \Drupal\node\NodeInterface $node
 *   The node the cross content relates to: the node of the page, or the node
 *   named by q[entity_id]. Never listed.
 * @param array $context
 *   The context, with the keys:
 *   - node_type: (\Drupal\node\NodeTypeInterface) the content type of the
 *     field resource, with the cross content settings;
 *   - bundles: (string[]) the bundles listed;
 *   - langcode: (string) the language of the nodes;
 *   - limit: (int) the number of nodes the query returns at most;
 *   - completion: (bool) TRUE for the query of the nodes that complete the
 *     list, without the terms;
 *   - cacheability: (\Drupal\Core\Cache\RefinableCacheableDependencyInterface)
 *     the cacheability of the field value. Add to it the cache tags and
 *     contexts of what the condition depends on (a route, a term, a config).
 */
function hook_vactory_cross_content_query_alter(QueryInterface &$query, NodeInterface $node, array $context) {
  if ($node->bundle() !== 'vactory_news' || !$node->hasField('field_region')) {
    return;
  }
  // Only the news of the same region.
  $region = $node->get('field_region')->target_id;
  if ($region) {
    $query->condition('field_region', $region);
  }
  // Keep the latest ones.
  $query->sort('field_vactory_date', 'DESC');
  $context['cacheability']->addCacheTags(['config:vactory_news.settings']);
}
