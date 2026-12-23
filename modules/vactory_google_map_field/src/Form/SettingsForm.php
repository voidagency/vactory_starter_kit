<?php

namespace Drupal\vactory_google_map_field\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_google_map_field\GoogleMapsApiKey;

/**
 * Google Maps API key of the map widgets (Redmine #73026).
 *
 * The key can also be set in settings.php
 * ($config['vactory_google_map_field.settings']['map_api_key']): that value
 * wins over the one saved here, and the form says so.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'vactory_google_map_field_settings';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [GoogleMapsApiKey::CONFIG];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['map_api_key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Google Maps API key'),
      '#config_target' => GoogleMapsApiKey::CONFIG . ':map_api_key',
      '#maxlength' => 255,
      '#description' => $this->t('Key of the site (Maps JavaScript API and Places API), restricted to the domains of the back office. Used by the map of the coordinate widgets. Empty: the key of the locator settings is used, if any; without a key, no map.'),
    ];
    $overridden = $this->configFactory()->get(GoogleMapsApiKey::CONFIG)->hasOverrides('map_api_key');
    if ($overridden) {
      // The saved value is not the one in use: say it next to the field.
      $form['map_api_key']['#description'] = $this->t('The key in use is set in settings.php and takes precedence: the value of this field is saved but not used.');
    }
    return parent::buildForm($form, $form_state);
  }

}
