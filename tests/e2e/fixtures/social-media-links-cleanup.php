<?php

/**
 * @file
 * Restores block.block.socialmedialinks (Redmine #72409).
 *
 * Puts the block back as social-media-links-setup.php found it.
 */

$original = \Drupal::state()->get('e2e_social_media_links_original');
if (is_array($original)) {
  \Drupal::configFactory()->getEditable('block.block.socialmedialinks')
    ->setData($original)
    ->save();
  \Drupal::state()->delete('e2e_social_media_links_original');
  drupal_flush_all_caches();
}
