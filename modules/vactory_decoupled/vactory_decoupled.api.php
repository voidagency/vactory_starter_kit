<?php

/**
 * @file
 * Hooks specific to the Vactory decoupled module.
 */

use Drupal\Core\Cache\CacheableMetadata;

/**
 * Alter the internal block classification.
 *
 * @param string $classification
 *   The block classification to be altered.
 * @param array $block_info
 *   The block info.
 */
function hook_internal_block_classification_alter(string &$classification, array $block_info) {
  if (isset($block_info['content']) && is_array($block_info['content']) && isset($block_info['content']['widget_id'])) {
    [$provider] = explode(':', $block_info['content']['widget_id']);
    if (strpos($provider, 'video_help') !== FALSE) {
      // Change block classification to video_help.
      $classification = 'video_help';
    }
  }
}

/**
 * Alter DF components format.
 *
 * @param mixed $value
 *   The component value.
 * @param array $info
 *   DF settings infos.
 * @param Drupal\Core\Cache\CacheableMetadata $cacheability
 *   DF settings infos.
 */
function hook_decoupled_df_format_alter(&$value, $info, CacheableMetadata &$cacheability) {
  if ($info['type'] === 'webform_decoupled' && !empty($value)) {
    $webform_id = $value['id'];
    $value['elements'] = \Drupal::service('vactory.webform.normalizer')->normalize($webform_id);
    $cacheability->setCacheTags(['webform_list']);
  }
}

/**
 * Alter entity reference select options.
 *
 * @param array $entities
 *   Array of entities.
 * @param array $info
 *   DF info.
 * @param Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Related cacheability object.
 */
function hook_decoupled_entity_reference_options_alter(array &$entities, array &$info, CacheableMetadata $cacheability) {
  if (isset($info['uuid']) && $info['uuid'] = 'vactory_news:listing') {
    // Filter options (remove term with label Action).
    $entities = array_filter($entities, function ($entity) {
      return $entity->label() !== 'Action';
    });
  }
}

/**
 * Alter internal blocks cacheability.
 *
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Related cacheability object.
 * @param \Drupal\Core\Entity\EntityInterface $entity
 *   Related node entity.
 * @param array $value
 *   Array of internal blocks infos.
 */
function hook_internal_blocks_cacheability_alter(CacheableMetadata $cacheability, $entity, $value) {
  if ($entity instanceof \Drupal\node\NodeInterface && $entity->bundle() === 'vactory_page') {
    $cacheability->addCacheTags(['locator_entity_list']);
  }
}

/**
 * Alter the internal blocks of a node.
 *
 * @param array $value
 *   Array of internal blocks infos, to alter.
 * @param \Drupal\Core\Entity\EntityInterface $entity
 *   Related node entity.
 * @param \Drupal\Core\Cache\CacheableMetadata $cacheability
 *   Cacheability of the internal blocks: add that of what a block added
 *   here depends on (a processed dynamic field, an entity, a config).
 */
function hook_node_internal_blocks_alter(array &$value, $entity, CacheableMetadata $cacheability) {
  $value[] = ['id' => 'my_block', 'region' => 'footer', 'content' => []];
  $cacheability->addCacheTags(['config:my_module.settings']);
}

/**
 * Alter DF dynamic_api_fetch config.
 *
 * @param array $api_config
 *   The configuration of the API call.
 * @param array $info
 *   The dynamic field info.
 */
function hook_dynamic_api_fetch_config_alter($api_config, $info) {
  if (isset($info['uuid']) && $info['uuid'] = 'vactory_news:fetch') {
    // Alter config here.
    $api_config['header']['api-key'] = '094bd386-a4af-492d-83dd-8c7deb02ba2e';
  }
}

/**
 * Alter DF dynamic_api_fetch response.
 *
 * @param array $result
 *   The result of the API call.
 * @param array $info
 *   The dynamic field info.
 */
function hook_dynamic_api_fetch_result_alter($result, $info) {
  if (isset($info['uuid']) && $info['uuid'] = 'vactory_news:fetch') {
    // Alter response here.
    $result['news'] = $result['posts'] ?? $result['error'];
  }
}

/**
 * Alter menu controller response.
 *
 * The answer of the menus endpoint is cached (Redmine #72868). Data that does
 * not come from the menu link itself (a processed dynamic field, a node, a
 * config) adds its cacheability to $cacheability; a dynamic field template is
 * processed with a CacheableMetadata as second argument of
 * DynamicFieldManager::process(), then added. While an implementation
 * has no $cacheability parameter, the answer stays uncacheable (deprecated
 * in vactory_starter_kit:3.4.2, cached anyway in vactory_starter_kit:4.0.0).
 *
 * @param array $returnArray
 *   The link as sent to the front.
 * @param \Drupal\Core\Menu\MenuLinkInterface $link
 *   The menu link.
 * @param string $menu_name
 *   The menu name.
 * @param \Drupal\Core\Cache\CacheableMetadata|null $cacheability
 *   The cacheability of the answer.
 */
function hook_menu_api_alter(&$returnArray, $link, $menu_name, ?CacheableMetadata $cacheability = NULL) {
  $nid = $link->getRouteParameters()['node'] ?? NULL;
  if ($menu_name == 'main' && $nid) {
    $node = \Drupal::entityTypeManager()->getStorage('node')->load($nid);
    $returnArray['highlight'] = $node?->label();
    $cacheability?->addCacheableDependency($node);
  }
}
