<?php

namespace Drupal\vactory_decoupled;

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
   * json_api_collection of the template are replaced.
   */
  public static function validateWidget(array &$element, FormStateInterface $form_state): void {
    $locked = self::lockedSettings(\Drupal::currentUser());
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
   * Replaces the locked settings of every collection of a widget value.
   *
   * @param array $data
   *   The value sent: components (numeric keys) and extra_field.
   * @param array $saved
   *   The saved value of the same widget, or an empty array.
   * @param array $settings
   *   The settings of the template.
   * @param string[] $locked
   *   The keys of the locked settings.
   *
   * @return array
   *   The value, with the locked settings of the saved value or template.
   */
  public static function lockData(array $data, array $saved, array $settings, array $locked): array {
    foreach (self::collectionPaths($settings) as [$section, $path, $template]) {
      $keys = $section === 'extra_fields' ? [['extra_field']] : array_map(fn($key) => [$key], array_filter(array_keys($data), 'is_int'));
      foreach ($keys as $prefix) {
        $parents = array_merge($prefix, $path);
        $value = self::get($data, $parents);
        if ($value === NULL) {
          // No collection sent: nothing is queried.
          continue;
        }
        // Not a collection value: only the locked settings are kept.
        $value = is_array($value) ? $value : [];
        $previous = self::get($saved, $parents);
        $reference = is_array($previous) ? $previous + $template : $template;
        foreach ($locked as $key) {
          if (array_key_exists($key, $reference)) {
            $value[$key] = $reference[$key];
          }
          else {
            unset($value[$key]);
          }
        }
        self::set($data, $parents, $value);
      }
    }
    return $data;
  }

  /**
   * The json_api_collection fields of a template.
   *
   * @return array
   *   Section, path in a component (or in extra_field) and default value of
   *   the template, for each collection.
   */
  protected static function collectionPaths(array $settings): array {
    $paths = [];
    foreach (['fields', 'extra_fields'] as $section) {
      foreach ($settings[$section] ?? [] as $name => $field) {
        if (!is_array($field)) {
          continue;
        }
        $fields = str_starts_with((string) $name, 'group_') ? $field : [NULL => $field];
        foreach ($fields as $key => $info) {
          if (is_array($info) && ($info['type'] ?? NULL) === 'json_api_collection') {
            $default = $info['options']['#default_value'] ?? [];
            $paths[] = [$section, $key === '' ? [$name] : [$name, $key], is_array($default) ? $default : []];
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
