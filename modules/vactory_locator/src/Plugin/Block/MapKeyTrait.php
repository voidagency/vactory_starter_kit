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
