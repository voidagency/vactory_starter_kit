<?php

namespace Drupal\vactory_locator\Plugin\Block;

use Drupal\Core\Url;

/**
 * Google Maps key of the locator blocks.
 *
 * The key is the one of the site (locator settings). The profile ships none:
 * without a key the map is not loaded (Redmine #72414).
 */
trait MapKeyTrait {

  /**
   * {@inheritdoc}
   */
  public function build() {
    $map_key = $this->mapKey();
    if ($map_key === '') {
      return $this->buildWithoutMapKey();
    }
    return $this->buildMap($map_key);
  }

  /**
   * Build of the block when the site has a Google Maps key.
   *
   * @param string $map_key
   *   The Google Maps key of the site.
   *
   * @return array
   *   The render array of the map.
   */
  abstract protected function buildMap(string $map_key): array;

  /**
   * Returns a value when it is not empty, else the default.
   *
   * @param array $values
   *   The values, for example the block configuration.
   * @param string $key
   *   The key of the value.
   * @param mixed $default
   *   The default when the value is missing or empty.
   *
   * @return mixed
   *   The value or the default.
   */
  protected function valueOr(array $values, string $key, $default) {
    return !empty($values[$key]) ? $values[$key] : $default;
  }

  /**
   * Returns the Google Maps key of the site, or an empty string.
   */
  protected function mapKey(): string {
    return trim((string) \Drupal::config('vactory_locator.settings')->get('map_api_key'));
  }

  /**
   * Build of a locator block when the site has no Google Maps key.
   *
   * Visitors get nothing; administrators of the locator are told where to set
   * the key. The missing key is logged.
   */
  protected function buildWithoutMapKey(): array {
    \Drupal::logger('vactory_locator')->warning('The locator map is not displayed: no Google Maps API key is set in the locator settings.');
    $build = [
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => ['config:vactory_locator.settings'],
      ],
    ];
    if (\Drupal::currentUser()->hasPermission('administer locator entity entities')) {
      $build['#markup'] = $this->t('The map is not displayed: set the Google Maps API key in the <a href=":url">locator settings</a>.', [
        ':url' => Url::fromRoute('vactory_locator.settings_form')->toString(),
      ]);
    }
    return $build;
  }

}
