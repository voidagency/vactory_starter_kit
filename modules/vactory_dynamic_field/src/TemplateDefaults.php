<?php

namespace Drupal\vactory_dynamic_field;

/**
 * Merges the value saved by a contributor with the defaults of the template.
 *
 * The value saved from the popin wins over the default value of the template
 * (Redmine #73181). The default stays for a key the value does not have.
 *
 * @api
 */
final class TemplateDefaults {

  /**
   * A dynamic_views value, with the defaults of its template.
   *
   * Recursive: in a nested setting (fields, filters, vocabularies), the saved
   * key wins and a key only in the template is kept. A list (args) is taken
   * whole from the value. A saved '', NULL or [] is a field left empty in the
   * popin, which stores every key of the element: the default of the template
   * applies, as before (a limit left empty takes the limit of the template,
   * fields left empty the fields of the template).
   *
   * @param array $defaults
   *   The default value of the template.
   * @param array $value
   *   The value saved by the contributor.
   *
   * @return array
   *   The value to render.
   */
  public static function dynamicViews(array $defaults, array $value): array {
    foreach ($value as $key => $item) {
      if (($item === '' || $item === NULL || $item === []) && array_key_exists($key, $defaults)) {
        continue;
      }
      if (is_array($item) && isset($defaults[$key]) && is_array($defaults[$key]) && !array_is_list($item) && !array_is_list($defaults[$key])) {
        $item = self::dynamicViews($defaults[$key], $item);
      }
      $defaults[$key] = $item;
    }
    return $defaults;
  }

  /**
   * A json_api_collection value, with the defaults of its template.
   *
   * The saved keys win, an empty one too: the popin shows the saved value
   * over the template, so an empty field there is rendered empty. The same
   * merge as the answer read by the front has always done.
   *
   * @param array $defaults
   *   The default value of the template.
   * @param array $value
   *   The value saved by the contributor.
   *
   * @return array
   *   The value to render.
   */
  public static function jsonApiCollection(array $defaults, array $value): array {
    return array_merge($defaults, $value);
  }

}
