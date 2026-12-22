<?php

namespace Drupal\vactory_google_map_field;

use Drupal\Component\Utility\UrlHelper;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;

/**
 * Google Maps API key of the site, used by the map widgets of the back office.
 *
 * The profile ships no key (Redmine #73026): the key of the site is read from
 * vactory_google_map_field.settings:map_api_key (settings form, drush or
 * settings.php), or, when empty, from the locator settings
 * (vactory_locator.settings:map_api_key, entered in the back office), as the
 * locator entity form uses the widget.
 * Without a key, the Google Maps script is not loaded.
 */
class GoogleMapsApiKey {

  use StringTranslationTrait;

  /**
   * Name of the config object holding the key.
   */
  public const CONFIG = 'vactory_google_map_field.settings';

  /**
   * Config object of the locator, whose key is used when CONFIG has none.
   */
  public const LOCATOR_CONFIG = 'vactory_locator.settings';

  /**
   * Whether the missing key was logged during this request.
   */
  protected bool $missingKeyLogged = FALSE;

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected AccountInterface $currentUser,
    protected LoggerChannelInterface $logger,
  ) {}

  /**
   * Returns the key of the site, or an empty string.
   */
  public function get(): string {
    foreach ([self::CONFIG, self::LOCATOR_CONFIG] as $name) {
      $key = trim((string) $this->configFactory->get($name)->get('map_api_key'));
      if ($key !== '') {
        return $key;
      }
    }
    return '';
  }

  /**
   * Returns the URL of the Google Maps script, or NULL without a key.
   */
  public function scriptUrl(): ?string {
    $key = $this->get();
    if ($key === '') {
      return NULL;
    }
    return '//maps.googleapis.com/maps/api/js?' . UrlHelper::buildQuery([
      'libraries' => 'places',
      'key' => $key,
    ]);
  }

  /**
   * Element shown in place of a map widget when the site has no key.
   *
   * Editors still enter the coordinates; administrators are told how to set
   * the key. The missing key is logged once per request, however many map
   * widgets the form has.
   */
  public function missingKeyElement(): array {
    if (!$this->missingKeyLogged) {
      $this->missingKeyLogged = TRUE;
      $this->logger->warning('The map of the widget is not displayed: no Google Maps API key is set (@config:map_api_key or @locator:map_api_key).', [
        '@config' => self::CONFIG,
        '@locator' => self::LOCATOR_CONFIG,
      ]);
    }
    $element = [
      '#cache' => [
        'contexts' => ['user.permissions'],
        'tags' => ['config:' . self::CONFIG, 'config:' . self::LOCATOR_CONFIG],
      ],
    ];
    if ($this->currentUser->hasPermission('administer site configuration')) {
      $element['#markup'] = $this->t('The map is not displayed: no Google Maps API key is set for the site. Set it in the <a href=":url">Google Map Field settings</a> (or in settings.php).', [
        ':url' => Url::fromRoute('vactory_google_map_field.settings_form')->toString(),
      ]);
    }
    return $element;
  }

}
