<?php

namespace Drupal\vactory_content_inline_edit;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Merges the values sent by the inline edit into the data of a component.
 *
 * Only the fields of the component, of a type the inline edit shows, are
 * changed; a formatted text keeps its stored format, which the user must be
 * allowed to use.
 */
final class WidgetDataUpdater {

  /**
   * Field types the inline edit shows.
   */
  private const EDITABLE_TYPES = [
    'text',
    'textarea',
    'text_format',
    'image',
    'video',
    'file',
    'remote_video',
    'url_extended',
  ];

  /**
   * Constructs the updater.
   */
  public function __construct(
    private readonly AccountInterface $account,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the widget data with the submitted values merged in.
   *
   * @param array $widgetData
   *   The stored widget data.
   * @param array $updatedData
   *   The submitted values: "extra_fields", and "components" keyed by index.
   * @param array $settings
   *   The settings of the widget.
   *
   * @throws \InvalidArgumentException
   *   A submitted field is not an editable field of the widget.
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   The user may not use the format of a submitted formatted text.
   */
  public function update(array $widgetData, array $updatedData, array $settings): array {
    if (isset($updatedData['extra_fields'])) {
      $widgetData['extra_field'] = $this->mergeFields(
        $this->asArray($widgetData['extra_field'] ?? []),
        $this->asArray($updatedData['extra_fields']),
        $settings['extra_fields'] ?? []
      );
    }
    foreach ($this->asArray($updatedData['components'] ?? []) as $index => $fields) {
      if (!is_int($index)) {
        throw new \InvalidArgumentException('Invalid component index.');
      }
      $widgetData[$index] = $this->mergeFields(
        $this->asArray($widgetData[$index] ?? []),
        $this->asArray($fields),
        $settings['fields'] ?? []
      );
    }
    return $widgetData;
  }

  /**
   * Merges submitted fields into stored ones, as their settings allow.
   */
  private function mergeFields(array $stored, array $submitted, array $settings): array {
    foreach ($submitted as $name => $value) {
      $fieldSettings = $settings[$name] ?? NULL;
      if (!is_array($fieldSettings)) {
        throw new \InvalidArgumentException('Unknown field.');
      }
      $stored[$name] = str_starts_with((string) $name, 'group_')
        ? $this->mergeFields($this->asArray($stored[$name] ?? []), $this->asArray($value), $fieldSettings)
        : $this->mergeValue($stored[$name] ?? NULL, $value, $fieldSettings);
    }
    return $stored;
  }

  /**
   * Returns the new value of a field.
   */
  private function mergeValue(mixed $stored, mixed $value, array $settings): mixed {
    $type = $settings['type'] ?? NULL;
    if (!in_array($type, self::EDITABLE_TYPES, TRUE)) {
      throw new \InvalidArgumentException('Field not editable inline.');
    }
    return match ($type) {
      'url_extended' => array_merge(
        is_array($stored) ? $stored : [],
        array_intersect_key($this->asArray($value), ['title' => 0, 'url' => 0])
      ),
      'text_format' => $this->mergeFormattedText($stored, $value, $settings),
      'text', 'textarea' => $this->asText($value),
      default => $value,
    };
  }

  /**
   * Returns a formatted text with the submitted value and the stored format.
   */
  private function mergeFormattedText(mixed $stored, mixed $value, array $settings): array {
    $stored = is_array($stored) ? $stored : [];
    $format_id = $stored['format'] ?? $settings['options']['#format'] ?? NULL;
    $format = $format_id ? $this->entityTypeManager->getStorage('filter_format')->load($format_id) : NULL;
    if (!$format || !$format->access('use', $this->account)) {
      throw new AccessDeniedHttpException('Text format not allowed.');
    }
    $stored['value'] = (string) ($this->asArray($value)['value'] ?? '');
    $stored['format'] = $format->id();
    return $stored;
  }

  /**
   * Returns a plain text value.
   */
  private function asText(mixed $value): string {
    if (!is_scalar($value)) {
      throw new \InvalidArgumentException('Invalid text.');
    }
    return (string) $value;
  }

  /**
   * Returns the value if it is an array, an empty array otherwise.
   */
  private function asArray(mixed $value): array {
    return is_array($value) ? $value : [];
  }

}
