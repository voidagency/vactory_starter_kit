<?php

namespace Drupal\Tests\vactory_dynamic_field\Unit;

use Drupal\Component\Serialization\Yaml;
use Drupal\Tests\UnitTestCase;

/**
 * Keys of the settings.yml of the templates shipped by the profile.
 *
 * A misspelled key is ignored without an error: "lable" left a field
 * without its label (and its modal failed), "option" dropped "#required",
 * "extra_filds" hid the extra fields (Redmine #72854). Every key of a
 * template, of its fields and of the groups of fields must be one that the
 * modal of the field (ModalForm) or the JSON:API output reads.
 *
 * @group vactory_dynamic_field
 */
class TemplateSettingsKeysTest extends UnitTestCase {

  /**
   * Keys of a template.
   */
  const TEMPLATE_KEYS = [
    'name',
    'category',
    'enabled',
    'multiple',
    'limit',
    'fields',
    'extra_fields',
    'infos',
  ];

  /**
   * Keys of a field.
   *
   * "placeholder_value" is read by no code (24 fields of the profile): kept
   * as allowed, without effect.
   */
  const FIELD_KEYS = ['type', 'label', 'options', 'conditions', 'placeholder_value'];

  /**
   * Keys of a group of fields (key starting with "group_"), besides fields.
   */
  const GROUP_KEYS = ['g_title', 'g_name', 'g_conditions'];

  /**
   * Keys of the options of a field read as a definition, not a "#property".
   */
  const OPTION_DEFINITION_KEYS = ['args_filters'];

  /**
   * Every template of the profile uses known keys only.
   */
  public function testTemplateKeys(): void {
    $root = dirname(__DIR__, 5);
    $errors = [];
    $count = 0;
    $files = new \RegexIterator(new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/modules', \FilesystemIterator::SKIP_DOTS)), '#/widgets/.+/settings\.yml$#');
    foreach ($files as $file) {
      $count++;
      $path = substr($file->getPathname(), strlen($root) + 1);
      foreach ($this->unknownKeys(Yaml::decode(file_get_contents($file->getPathname())) ?? []) as $key) {
        $errors[] = "$path: $key";
      }
    }
    sort($errors);
    $this->assertGreaterThan(300, $count, 'Templates of the profile found.');
    $this->assertSame([], $errors, 'Unknown keys in the settings.yml of templates.');
  }

  /**
   * Unknown keys of a template, as paths.
   */
  protected function unknownKeys(array $settings): array {
    $unknown = array_diff(array_keys($settings), self::TEMPLATE_KEYS);
    foreach (['fields', 'extra_fields'] as $section) {
      foreach ($settings[$section] ?? [] as $name => $field) {
        if ($section === 'extra_fields' && $name === 'weight') {
          // Weight of the extra fields in the modal.
          continue;
        }
        if (!str_starts_with($name, 'group_')) {
          $unknown = array_merge($unknown, $this->unknownFieldKeys($field, "$section.$name"));
          continue;
        }
        foreach ($field as $key => $sub_field) {
          if (!in_array($key, self::GROUP_KEYS, TRUE)) {
            $unknown = array_merge($unknown, $this->unknownFieldKeys($sub_field, "$section.$name.$key"));
          }
        }
      }
    }
    return $unknown;
  }

  /**
   * Unknown keys of a field, as paths.
   */
  protected function unknownFieldKeys($field, string $path): array {
    if (!is_array($field)) {
      return [$path];
    }
    $unknown = [];
    foreach (array_diff(array_keys($field), self::FIELD_KEYS) as $key) {
      $unknown[] = "$path.$key";
    }
    // Options are properties of a form element: "#" first. "args_filters" is
    // the definition of the filters of a dynamic_views field, read by
    // DynamicViews::processElement() (Redmine #73227).
    $options = $field['options'] ?? NULL;
    foreach (array_keys(is_array($options) ? $options : []) as $key) {
      if (!str_starts_with($key, '#') && !in_array($key, self::OPTION_DEFINITION_KEYS, TRUE)) {
        $unknown[] = "$path.options.$key";
      }
    }
    return $unknown;
  }

}
