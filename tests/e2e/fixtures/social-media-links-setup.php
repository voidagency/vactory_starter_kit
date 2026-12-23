<?php

/**
 * @file
 * State of the parcours social-media-links-block.spec.ts (Redmine #72409).
 *
 * Run by `drush php:script`. Keeps the shipped block
 * block.block.socialmedialinks as it is (Drupal state), enables it, and
 * prints one JSON object: the theme of the block, its links as the module
 * renders them (platforms with a value, by weight, URL prefix of the
 * platform) and the platforms of the installed social_media_links version.
 * social-media-links-cleanup.php puts the block back.
 */

use Drupal\block\Entity\Block;

$block = Block::load('socialmedialinks');
if (!$block) {
  throw new \RuntimeException('block.block.socialmedialinks is missing.');
}
$config = \Drupal::configFactory()->getEditable('block.block.socialmedialinks');
\Drupal::state()->set('e2e_social_media_links_original', $config->getRawData());
$block->setStatus(TRUE)->save();

$platforms = \Drupal::service('plugin.manager.social_media_links.platform')->getPlatforms();
$settings = $block->get('settings');
$links = [];
foreach ($settings['platforms'] as $id => $platform) {
  if (($platform['value'] ?? '') === '' || !isset($platforms[$id])) {
    continue;
  }
  $links[] = [
    'id' => $id,
    'weight' => (int) $platform['weight'],
    'prefix' => $platforms[$id]['urlPrefix'],
    'url' => $platforms[$id]['urlPrefix'] . $platform['value'],
  ];
}
usort($links, fn ($a, $b) => $a['weight'] <=> $b['weight']);

echo json_encode([
  'theme' => $block->getTheme(),
  'default_theme' => \Drupal::config('system.theme')->get('default'),
  'links' => $links,
  'platforms' => array_keys($platforms),
]);
