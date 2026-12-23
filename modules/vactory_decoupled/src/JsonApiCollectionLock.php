<?php

namespace Drupal\vactory_decoupled;

use Drupal\Component\Utility\NestedArray;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Entity\TranslatableInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Settings of the JSON:API collections that only their administrators change.
 *
 * The settings that decide the query of a json_api_collection element
 * (resource, filters, entity queue, vocabularies, id, cache) are hidden from
 * an account without "administer field views dynamic field settings" (the
 * entity queue: without "administer entityqueue"). The value of a dynamic
 * field comes from the browser, as JSON: for such an account, these settings
 * are taken from the saved value of the field, or else from the template,
 * whatever the browser sends (Redmine #73134).
 *
 * The same for the settings of a json_api_cross_bundles element (its entity
 * type, not its bundles, which the form shows) and of a dynamic_views element
 * (view, display, limit, arguments, fields, vocabularies), hidden the same way
 * (Redmine #73144).
 */
class JsonApiCollectionLock {

  /**
   * Settings that decide the query, for administrators of these settings.
   */
  const SETTINGS = [
    'resource',
    'filters',
    'entity_queue_field_id',
    'vocabularies',
    'id',
    'cache_tags',
    'cache_contexts',
  ];

  /**
   * Settings locked without the permission, by type of element.
   *
   * Paths in the value of the element. The entity queue is locked as well
   * for an account without "administer entityqueue".
   */
  const LOCKED = [
    'json_api_collection' => [
      ['resource'],
      ['filters'],
      ['entity_queue_field_id'],
      ['vocabularies'],
      ['id'],
      ['cache_tags'],
      ['cache_contexts'],
    ],
    'json_api_cross_bundles' => [
      ['resource', 'entity_type'],
      ['filters'],
      ['entity_queue_field_id'],
      ['vocabularies'],
      ['id'],
      ['cache_tags'],
      ['cache_contexts'],
    ],
    'dynamic_views' => [
      ['views_id'],
      ['views_display_id'],
      ['limit'],
      ['args'],
      ['fields'],
      ['vocabularies'],
    ],
  ];

  /**
   * Settings locked for an account.
   *
   * @return string[]
   *   The keys of the settings the account may not change.
   */
  public static function lockedSettings(AccountInterface $account): array {
    $locked = $account->hasPermission('administer field views dynamic field settings') ? [] : self::SETTINGS;
    if (!$account->hasPermission('administer entityqueue')) {
      $locked[] = 'entity_queue';
    }
    return $locked;
  }

  /**
   * Settings locked for an account, by type of element.
   *
   * @return array
   *   The paths of the settings the account may not change, keyed by type of
   *   element; empty when the account may change them all.
   */
  public static function lockedPaths(AccountInterface $account): array {
    $settings = $account->hasPermission('administer field views dynamic field settings');
    $queue = $account->hasPermission('administer entityqueue');
    $locked = [];
    foreach (self::LOCKED as $type => $paths) {
      $paths = $settings ? [] : $paths;
      if (!$queue) {
        $paths[] = ['entity_queue'];
      }
      if ($paths !== []) {
        $locked[$type] = $paths;
      }
    }
    return $locked;
  }

  /**
   * The saved value of a dynamic field item, before the form changes it.
   *
   * @param \Drupal\Core\Field\FieldItemListInterface $items
   *   The items of the field, as the form builds them.
   * @param int $delta
   *   The delta of the item.
   *
   * @return array|null
   *   The saved widget_id and widget_data, or NULL for new content.
   */
  public static function savedValue(FieldItemListInterface $items, int $delta): ?array {
    $entity = $items->getEntity();
    if ($entity->isNew()) {
      return NULL;
    }
    $storage = \Drupal::entityTypeManager()->getStorage($entity->getEntityTypeId());
    $saved = $storage instanceof RevisionableStorageInterface && $entity->getLoadedRevisionId()
      ? $storage->loadRevision($entity->getLoadedRevisionId())
      : $storage->loadUnchanged($entity->id());
    if ($saved instanceof TranslatableInterface && $entity instanceof TranslatableInterface && $saved->hasTranslation($entity->language()->getId())) {
      $saved = $saved->getTranslation($entity->language()->getId());
    }
    $item = $saved?->get($items->getName())->get($delta);
    return $item ? ['widget_id' => $item->widget_id, 'widget_data' => $item->widget_data] : NULL;
  }

  /**
   * Element validate callback of the dynamic field widget.
   *
   * Runs on the submitted value of the item: the locked settings of each
   * element of the template (json_api_collection, json_api_cross_bundles,
   * dynamic_views) are replaced.
   */
  public static function validateWidget(array &$element, FormStateInterface $form_state): void {
    $locked = self::lockedPaths(\Drupal::currentUser());
    $value = $form_state->getValue($element['#parents']);
    if ($locked === [] || empty($value['widget_id']) || empty($value['widget_data']) || !is_string($value['widget_data'])) {
      return;
    }
    $data = json_decode($value['widget_data'], TRUE);
    $settings = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')->loadSettings($value['widget_id']);
    if (!is_array($data) || !is_array($settings) || $settings === []) {
      return;
    }
    $saved = $element['#json_api_collection_saved'] ?? NULL;
    $saved_data = ($saved['widget_id'] ?? NULL) === $value['widget_id'] ? json_decode((string) $saved['widget_data'], TRUE) : NULL;
    $locked_data = self::lockData($data, is_array($saved_data) ? $saved_data : [], $settings, $locked);
    if ($locked_data !== $data) {
      $value['widget_data'] = json_encode($locked_data);
      $form_state->setValueForElement($element, $value);
    }
  }

  /**
   * Replaces the locked settings of every element of a widget value.
   *
   * @param array $data
   *   The value sent: components (numeric keys) and extra_field.
   * @param array $saved
   *   The saved value of the same widget, or an empty array.
   * @param array $settings
   *   The settings of the template.
   * @param array $locked
   *   The paths of the locked settings, keyed by type of element (see
   *   lockedPaths()). A list of keys locks these settings of the
   *   json_api_collection elements only, as before #73144.
   *
   * @return array
   *   The value, with the locked settings of the saved value or template.
   */
  public static function lockData(array $data, array $saved, array $settings, array $locked): array {
    if (array_is_list($locked)) {
      $locked = ['json_api_collection' => array_map(fn($key) => [$key], $locked)];
    }
    foreach (self::elementPaths($settings, array_keys($locked)) as [$section, $path, $type, $template]) {
      $keys = $section === 'extra_fields' ? [['extra_field']] : array_map(fn($key) => [$key], array_filter(array_keys($data), 'is_int'));
      foreach ($keys as $prefix) {
        $parents = array_merge($prefix, $path);
        $value = self::get($data, $parents);
        if ($value === NULL) {
          // No element value sent: nothing is queried.
          continue;
        }
        // Not an element value: only the locked settings are kept.
        $value = is_array($value) ? $value : [];
        $previous = self::get($saved, $parents);
        $previous = is_array($previous) ? $previous : [];
        foreach ($locked[$type] as $setting) {
          self::lockSetting($value, $setting, $previous, $template);
        }
        self::set($data, $parents, $value);
      }
    }
    return $data;
  }

  /**
   * Sets a setting from the saved value, or the template, or removes it.
   */
  protected static function lockSetting(array &$value, array $setting, array $previous, array $template): void {
    // A parent sent as something else than an array is replaced.
    $parents = array_slice($setting, 0, -1);
    if ($parents !== [] && !is_array(NestedArray::getValue($value, $parents))) {
      NestedArray::setValue($value, $parents, [], TRUE);
    }
    foreach ([$previous, $template] as $reference) {
      $found = NestedArray::getValue($reference, $setting, $exists);
      if ($exists) {
        NestedArray::setValue($value, $setting, $found, TRUE);
        return;
      }
    }
    NestedArray::unsetValue($value, $setting);
  }

  /**
   * The elements of a template whose settings may be locked.
   *
   * @param array $settings
   *   The settings of the template.
   * @param string[] $types
   *   The types of the elements.
   *
   * @return array
   *   Section, path in a component (or in extra_field), type and default value
   *   of the template, for each element.
   */
  protected static function elementPaths(array $settings, array $types): array {
    $paths = [];
    foreach (['fields', 'extra_fields'] as $section) {
      foreach ($settings[$section] ?? [] as $name => $field) {
        if (!is_array($field)) {
          continue;
        }
        $fields = str_starts_with((string) $name, 'group_') ? $field : [NULL => $field];
        foreach ($fields as $key => $info) {
          if (is_array($info) && in_array($info['type'] ?? NULL, $types, TRUE)) {
            $default = $info['options']['#default_value'] ?? [];
            $path = $key === '' ? [$name] : [$name, $key];
            $paths[] = [$section, $path, $info['type'], is_array($default) ? $default : []];
          }
        }
      }
    }
    return $paths;
  }

  /**
   * A nested value, or NULL.
   */
  protected static function get(array $array, array $parents) {
    foreach ($parents as $parent) {
      if (!is_array($array) || !array_key_exists($parent, $array)) {
        return NULL;
      }
      $array = $array[$parent];
    }
    return $array;
  }

  /**
   * Sets a nested value.
   */
  protected static function set(array &$array, array $parents, $value): void {
    $ref = &$array;
    foreach ($parents as $parent) {
      $ref = &$ref[$parent];
    }
    $ref = $value;
  }

}
