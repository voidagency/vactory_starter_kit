<?php

/**
 * @file
 * Post update functions for the Vactory starter kit profile.
 */

/**
 * Removes the orphan entry of twig_extender when its code is gone.
 *
 * Redmine #72412.
 *
 * The profile removed drupal/twig_extender from its composer in January 2022
 * (Redmine #31099) without uninstalling it on the existing sites: a site that
 * had it enabled keeps an entry in the system.schema key/value storage, and
 * possibly in core.extension and its configuration, for a module whose code is
 * gone. Drupal then reports it at every drush updb and in the log ("Module
 * twig_extender has an entry in the system.schema key/value storage, but is
 * missing from your site"). Its Twig plugins (VactoryImage, VactoryImageURL)
 * are replaced by vactory_core's TwigExtension (vactory_image, get_image_url).
 *
 * The entry, the listing in core.extension and any configuration of the module
 * are deleted, but only when the code of the module is absent from the site: a
 * site that still has the code (enabled or disabled) keeps them. A site where
 * nothing is left is left as it is, and a site without any configuration of
 * the module does not fail.
 */
function vactory_starter_kit_post_update_remove_twig_extender_orphan() {
  $module = 'twig_extender';
  // The module list cache may still list a module whose code was removed by
  // composer install (drush cr is not run before drush updb): scan the code.
  if (array_key_exists($module, \Drupal::service('extension.list.module')->reset()->getList())) {
    return t('twig_extender is present in the code: its entry and configuration are kept.');
  }
  $deleted = [];
  foreach (\Drupal::configFactory()->listAll($module . '.') as $name) {
    \Drupal::configFactory()->getEditable($name)->delete();
    $deleted[] = $name;
  }
  $schema = \Drupal::keyValue('system.schema');
  $had_entry = $schema->has($module);
  $schema->delete($module);
  $extension = \Drupal::configFactory()->getEditable('core.extension');
  $listed = array_key_exists($module, (array) $extension->get('module'));
  if ($listed) {
    $extension->clear('module.' . $module)->save();
  }
  if (!$had_entry && !$listed && !$deleted) {
    return t('Nothing to do.');
  }
  $parts = [];
  if ($had_entry) {
    $parts[] = 'the system.schema entry is deleted';
  }
  if ($listed) {
    $parts[] = 'removed from core.extension';
  }
  if ($deleted) {
    $parts[] = 'configuration deleted: ' . implode(', ', $deleted);
  }
  return t('twig_extender, whose code is gone: @parts.', ['@parts' => implode('; ', $parts)]);
}
