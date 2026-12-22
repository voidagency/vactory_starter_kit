<?php

namespace Drupal\vactory_locator\Plugin\Block;

use Drupal\Core\Block\BlockBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Block\BlockPluginInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;

/**
 * Provides a "Vactory Locator Block " block.
 *
 * @Block(
 *   id = "vactory_locator_block",
 *   admin_label = @Translation("Vactory Locator Block"),
 *   category = @Translation("Vactory")
 * )
 */
class VactoryLocatorBlock extends BlockBase implements BlockPluginInterface {

  use MapKeyTrait;

  /**
   * {@inheritdoc}
   */
  public function blockForm($form, FormStateInterface $form_state) {
    $form = parent::blockForm($form, $form_state);
    // Get site default stream wrapper.
    $default_stream_wrapper = \Drupal::config('system.file')
      ->get('default_scheme');
    $config = $this->getConfiguration();
    $terms = $term = \Drupal::entityTypeManager()->getStorage('taxonomy_term')->loadByProperties(['vid' => 'locator_category']);
    $options = [
      'all' => t('ALL'),
    ];
    foreach ($terms as $term) {
      $options[$term->tid->value] = $term->name->value;
    }
    $form['locator_category'] = [
      '#type' => 'select',
      '#multiple' => TRUE,
      '#title' => $this->t('Item Category'),
      '#description' => $this->t('Choose item category if you want to display a specific category of items in map'),
      '#options' => $options,
      '#default_value' => $config['locator_category'] ?? '',
    ];

    $form['google_places'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Enable google places input search'),
      '#default_value' => $config['google_places'] ?? 0,
    ];

    $form['google_places_mixte'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use both google places search input and agencies search input'),
      '#default_value' => $config['google_places_mixte'] ?? 0,
      '#states' => [
        'visible' => [
          'input[name="settings[google_places]"]' => ['checked' => TRUE],
        ],
      ],
    ];

    $form['activate_overlay'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Activer overlay'),
      '#default_value' => $config['activate_overlay'] ?? 0,
    ];

    $form['overlay'] = [
      '#type'  => 'details',
      '#title' => t('Overlay Settings'),
      '#group' => 'tabs',
    ];

    $form['overlay']['picture_overlay'] = [
      '#type' => 'media_library',
      '#title' => t('picture overlay'),
      '#allowed_bundles' => ['image'],
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg gif'],
        'FileSizeLimit' => ['fileLimit' => 25600000],
      ],
      '#required' => FALSE,
      '#default_value' => $config['picture_overlay'] ?? '',
    ];

    $form['overlay']['picture_overlay_mobile'] = [
      '#type' => 'media_library',
      '#title' => t('picture overlay mobile'),
      '#allowed_bundles' => ['image'],
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png jpg jpeg gif'],
        'FileSizeLimit' => ['fileLimit' => 25600000],
      ],
      '#required' => FALSE,
      '#default_value' => $config['picture_overlay_mobile'] ?? '',
    ];

    $form['overlay']['btn_overlay'] = [
      '#type' => 'textfield',
      '#title' => $this->t('button overlay titre'),
      '#default_value' => $config['btn_overlay'] ?? '',
      '#required' => FALSE,
    ];

    $form['map_markers'] = [
      '#type'  => 'details',
      '#title' => t('Map markers settings'),
      '#group' => 'tabs',
    ];

    $form['map_markers'] += $this->markerElements('locator_marker', 'marker', [
      $this->t('Map marker'),
      $this->t('Map marker height'),
      $this->t('Map marker width'),
    ], $config, $default_stream_wrapper);
    $form['map_markers'] += $this->markerElements('locator_cluster', 'marker_cluster', [
      $this->t('Map marker cluster'),
      $this->t('Map marker cluster height'),
      $this->t('Map marker cluster width'),
    ], $config, $default_stream_wrapper);

    return $form;
  }

  /**
   * Builds the image, height and width elements of a map marker.
   *
   * @param string $key
   *   The key of the image element; the size elements add _height, _width.
   * @param string $directory
   *   The upload directory, under locator/.
   * @param array $titles
   *   The titles of the image, height and width elements.
   * @param array $config
   *   The block configuration.
   * @param string $stream_wrapper
   *   The default stream wrapper.
   *
   * @return array
   *   The elements.
   */
  protected function markerElements($key, $directory, array $titles, array $config, $stream_wrapper) {
    $elements[$key] = [
      '#type' => 'media_library',
      '#title' => $titles[0],
      '#allowed_bundles' => ['image'],
      '#upload_validators' => [
        'FileExtension' => ['extensions' => 'png svg'],
        'FileSizeLimit' => ['fileLimit' => 25600000],
      ],
      '#upload_location' => $stream_wrapper . '://locator/' . $directory,
      '#required' => FALSE,
      '#default_value' => $config[$key] ?? '',
    ];
    foreach (['height' => $titles[1], 'width' => $titles[2]] as $dimension => $title) {
      $elements[$key . '_' . $dimension] = [
        '#type' => 'number',
        '#title' => $title,
        '#description' => $this->t('Size should be written in px'),
        '#min' => 0,
        '#required' => FALSE,
        '#default_value' => $config[$key . '_' . $dimension] ?? '',
      ];
    }
    return $elements;
  }

  /**
   * {@inheritdoc}
   */
  public function blockSubmit($form, FormStateInterface $form_state) {
    /* to get the values for the colapse fields */
    $values = $form_state->getValues();

    $file_url_generator = \Drupal::service('file_url_generator');
    if ($values['map_markers']['locator_marker']) {
      /* Fetch the array of the file stored temporarily in database */
      // $image = $form_state->getValue('locator_marker');
      $image = $values['map_markers']['locator_marker'];

      /* Load image from the media library */
      $media = Media::load($image);

      if (isset($media) && !empty($media)) {
        /* Getting the file id */
        $fid = $media->field_media_image->target_id;

        /* Load the object of the file by it's fid */
        $file = File::load($fid);

        /* Set the status flag permanent of the file object */
        $file->setPermanent();

        /* Save the file in database */
        $file->save();

        $marker_url = $file_url_generator->transformRelative(\Drupal::service('stream_wrapper_manager')->getViaUri($file->getFileUri())->getExternalUrl());

      }
    }

    if ($image = $values['map_markers']['locator_cluster']) {
      // $image = $form_state->getValue('locator_cluster');
      $image = $values['map_markers']['locator_cluster'];
      $media = Media::load($image);
      if (isset($media) && !empty($media)) {
        $fid = $media->field_media_image->target_id;
        $file = File::load($fid);
        $file->setPermanent();
        $file->save();
        $cluster_url = $file_url_generator->transformRelative(\Drupal::service('stream_wrapper_manager')->getViaUri($file->getFileUri())->getExternalUrl());
      }
    }

    if ($values['overlay']['picture_overlay']) {
      $image = $values['overlay']['picture_overlay'];
      $media = Media::load($image);
      if (isset($media) && !empty($media)) {
        $fid = $media->field_media_image->target_id;
        $file = File::load($fid);
        $file->setPermanent();
        $file->save();
        $overlay_url = $file_url_generator->transformRelative(\Drupal::service('stream_wrapper_manager')->getViaUri($file->getFileUri())->getExternalUrl());
      }
    }

    if ($values['overlay']['picture_overlay_mobile']) {
      $image = $values['overlay']['picture_overlay_mobile'];
      $media = Media::load($image);
      if (isset($media) && !empty($media)) {
        $fid = $media->field_media_image->target_id;
        $file = File::load($fid);
        $file->setPermanent();
        $file->save();
        $overlay_url_mobile = $file_url_generator->transformRelative(\Drupal::service('stream_wrapper_manager')->getViaUri($file->getFileUri())->getExternalUrl());
      }
    }
    $this->configuration['locator_category'] = $form_state->getValue('locator_category');
    $this->configuration['locator_marker'] = $values['map_markers']['locator_marker'];
    $this->configuration['locator_marker_url'] = (isset($marker_url) && !empty($marker_url)) ? $marker_url : '';
    $this->configuration['locator_marker_height'] = $values['map_markers']['locator_marker_height'];
    $this->configuration['locator_marker_width'] = $values['map_markers']['locator_marker_width'];
    $this->configuration['locator_cluster'] = $values['map_markers']['locator_cluster'];
    $this->configuration['locator_cluster_url'] = (isset($cluster_url) && !empty($cluster_url)) ? $cluster_url : '';
    $this->configuration['locator_cluster_height'] = $values['map_markers']['locator_cluster_height'];
    $this->configuration['locator_cluster_width'] = $values['map_markers']['locator_cluster_width'];
    $this->configuration['picture_overlay'] = $values['overlay']['picture_overlay'];
    $this->configuration['picture_overlay_url'] = (isset($overlay_url) && !empty($overlay_url)) ? $overlay_url : '';
    $this->configuration['picture_overlay_mobile'] = $values['overlay']['picture_overlay_mobile'];
    $this->configuration['picture_overlay_mobile_url'] = (isset($overlay_url_mobile) && !empty($overlay_url_mobile)) ? $overlay_url_mobile : '';
    $this->configuration['btn_overlay'] = (!empty($values['overlay']['btn_overlay'])) ? $values['overlay']['btn_overlay'] : '';
    $this->configuration['activate_overlay'] = $form_state->getValue('activate_overlay');
    $this->configuration['google_places'] = $form_state->getValue('google_places');
    $this->configuration['google_places_mixte'] = $form_state->getValue('google_places_mixte');

    // @todo Change the autogenerated stub.
    parent::blockSubmit($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  protected function buildMap(string $map_key): array {
    $config = $this->getConfiguration();
    $locator_settings = \Drupal::config('vactory_locator.settings');
    $settings = $locator_settings->get();

    $category = $this->valueOr($config, 'locator_category', ['all']);
    $marker = $this->valueOr($config, 'locator_marker_url', $locator_settings->get('locator_default_marker_url'));
    $marker_height = $this->valueOr($config, 'locator_marker_height', FALSE);
    $marker_width = $this->valueOr($config, 'locator_marker_width', FALSE);
    $cluster = $this->valueOr($config, 'locator_cluster_url', '');
    $cluster_height = $this->valueOr($config, 'locator_cluster_height', FALSE);
    $cluster_width = $this->valueOr($config, 'locator_cluster_width', FALSE);
    $activate_overlay = $this->valueOr($config, 'activate_overlay', 0);
    $google_places = $this->valueOr($config, 'google_places', 0);
    $google_places_mixte = $this->valueOr($config, 'google_places_mixte', 0);
    $picture_overlay = $this->valueOr($config, 'picture_overlay_url', '');
    $picture_overlay_mobile = $this->valueOr($config, 'picture_overlay_mobile_url', '');
    $btn_overlay = $this->valueOr($config, 'btn_overlay', '');
    $use_geolocation = $this->valueOr($settings, 'use_geolocation', FALSE);
    $url_geolocation_marker = $this->valueOr($settings, 'url_geolocation_marker', NULL);
    $map_style = $this->valueOr($settings, 'map_style', '');
    $enable_filter = $this->valueOr($settings, 'enable_filter', FALSE);
    $lon = $this->valueOr($settings, 'lon', '');
    $lat = $this->valueOr($settings, 'lat', '');
    $zoom = $this->valueOr($settings, 'zoom', '');
    // Vactory locator view url.
    $view_url = '/vactory/locator/list/%';
    $path = str_replace('%', implode(",", $category), $view_url);
    $url = Url::fromUserInput($path, ['absolute' => TRUE, 'https' => TRUE])->toString();
    $countries = $this->googlePlacesCountries();
    return [
      '#url' => $url,
      '#enable_filter' => $enable_filter,
      '#theme' => 'map_block',
      '#content' => [
        'vactory_locator' => [
          'picture_overlay' => $picture_overlay,
          'picture_overlay_mobile' => $picture_overlay_mobile,
          'btn_overlay' => $btn_overlay,
          'isOverlayActivated' => $activate_overlay,
          'is_google_places' => $google_places,
          'is_google_places_mixte' => $google_places_mixte,
        ],
      ],
      '#attached' => [
        'library' => [
          'vactory_locator/vactory_locator.locator',
        ],
        'drupalSettings' => [
          'vactory_locator' => [
            'url' => $url,
            'url_marker' => $marker,
            'marker_height' => $marker_height,
            'marker_width' => $marker_width,
            'url_cluster' => $cluster,
            'cluster_height' => $cluster_height,
            'cluster_width' => $cluster_width,
            'map_key' => $map_key,
            'use_geolocation' => $use_geolocation,
            'url_geolocation_marker' => $url_geolocation_marker,
            'map_style' => $map_style,
            'lat' => $lat,
            'lon' => $lon,
            'zoom' => $zoom,
            'isOverlayActivated' => $activate_overlay,
            'isGooglePlaces' => $google_places,
            'isGooglePlacesMixte' => $google_places_mixte,
          ],
          'google_places' => [
            'enabled_countries' => $countries,
          ],
        ],
      ],
    ];
  }

  /**
   * Returns the countries of the Google Places search, in lower case.
   */
  private function googlePlacesCountries(): array {
    if (!\Drupal::moduleHandler()->moduleExists('vactory_google_places')) {
      return [];
    }
    $countries = \Drupal::config('vactory_google_places.settings')->get('countries');
    return array_values(array_map('strtolower', $countries ?? []));
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags() {
    return [
      'config:vactory_locator.settings',
      'locator_entity_type_list:vactory_locator',
    ];
  }

}
