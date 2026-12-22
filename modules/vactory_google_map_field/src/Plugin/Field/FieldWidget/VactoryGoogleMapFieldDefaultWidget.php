<?php

namespace Drupal\vactory_google_map_field\Plugin\Field\FieldWidget;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\WidgetBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_google_map_field\GoogleMapsApiKey;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Plugin implementation of the 'vactory_google_map_field_default' widget.
 *
 * @FieldWidget(
 *   id = "vactory_google_map_field_default",
 *   label = @Translation("Vactory Google Map Field default"),
 *   field_types = {
 *     "vactory_google_map_field"
 *   }
 * )
 */
class VactoryGoogleMapFieldDefaultWidget extends WidgetBase {

  /**
   * Google Maps API key of the site.
   */
  protected GoogleMapsApiKey $mapsApiKey;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->mapsApiKey = $container->get('vactory_google_map_field.api_key');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function formElement(FieldItemListInterface $items, $delta, array $element, array &$form, FormStateInterface $form_state) {
    $instance_delta = $items->getName() . '-' . $delta;
    $element += [
      '#type' => 'fieldset',
      '#title' => $this->t('Map'),
    ];
    // Without a key of the site, no map: the coordinates are entered by hand
    // (Redmine #73026).
    $has_map = $this->mapsApiKey->get() !== '';
    if ($has_map) {
      $element['#attached']['library'][] = 'vactory_google_map_field/google-map-field-widget-renderer';
      $element['#attached']['library'][] = 'vactory_google_map_field/google-map-apis';
    }

    $element['preview'] = [
      '#type' => 'item',
      '#title' => $this->t('Preview'),
      '#markup' => '<div class="google-map-field-preview" data-delta="' . $instance_delta . '"></div>',
      '#prefix' => '<div class="google-map-field-widget right">',
      '#suffix' => '</div>',
    ];

    $element['intro'] = [
      '#type' => 'markup',
      '#markup' => $this->t('Use the "Set Map" button for more options.'),
      '#prefix' => '<div class="google-map-field-widget left">',
    ];

    $element['lat'] = [
      '#title' => $this->t('Latitude'),
      '#type' => 'textfield',
      '#size' => 18,
      '#default_value' => $items[$delta]->lat ?? NULL,
      '#attributes' => [
        'data-lat-delta' => $instance_delta,
        'class' => [
          'google-map-field-watch-change',
        ],
      ],
    ];

    $element['lon'] = [
      '#title' => $this->t('Longitude'),
      '#type' => 'textfield',
      '#size' => 18,
      '#default_value' => $items[$delta]->lon ?? NULL,
      '#attributes' => [
        'data-lon-delta' => $instance_delta,
        'class' => [
          'google-map-field-watch-change',
        ],
      ],
      '#suffix' => '</div>',
    ];

    $element['zoom'] = [
      '#type' => 'hidden',
      '#default_value' => $items[$delta]->zoom ?? 9,
      '#attributes' => [
        'data-zoom-delta' => $instance_delta,
      ],
    ];

    $element['type'] = [
      '#type' => 'hidden',
      '#default_value' => $items[$delta]->type ?? 'roadmap',
      '#attributes' => [
        'data-type-delta' => $instance_delta,
      ],
    ];

    $element['actions'] = [
      '#type' => 'actions',
      '#attributes' => [
        'class' => ['field-map-actions'],
      ],
    ];

    $element['actions']['open_map'] = [
      '#type' => 'button',
      '#value' => $this->t('Set Map'),
      '#attributes' => [
        'data-delta' => $instance_delta,
        'id' => 'map_setter_' . $instance_delta,
      ],
    ];

    $element['actions']['clear_fields'] = [
      '#type' => 'button',
      '#value' => $this->t('Clear'),
      '#attributes' => [
        'data-delta' => $instance_delta,
        'id' => 'clear_fields_' . $instance_delta,
        'class' => [
          'google-map-field-clear',
        ],
      ],
    ];

    if (!$has_map) {
      unset($element['preview'], $element['actions']);
      $element['intro'] = ['#prefix' => $element['intro']['#prefix']] + $this->mapsApiKey->missingKeyElement();
    }

    return $element;
  }

}
