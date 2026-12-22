<?php

namespace Drupal\vactory_decoupled\Element;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\FormElement;
use Drupal\jsonapi_extras\ResourceType\ConfigurableResourceType;

/**
 * Provide a JSON API form element for retieving data collection from JSON:API.
 *
 * @FormElement("json_api_collection")
 */
class JsonApiCollectionElement extends FormElement {

  const DELIMITER = ',';

  /**
   * Settings that decide the query, for administrators of these settings.
   */
  const LOCKED_SETTINGS = [
    'resource',
    'filters',
    'entity_queue_field_id',
    'vocabularies',
    'id',
    'cache_tags',
    'cache_contexts',
  ];

  /**
   * {@inheritDoc}
   */
  public function getInfo() {
    $class = get_class($this);

    return [
      '#input'            => TRUE,
      '#default_value'    => [],
      '#process'          => [
        [$class, 'processElement'],
      ],
      '#element_validate' => [
        [$class, 'validateElement'],
      ],
      '#theme_wrappers'   => ['form_element'],
    ];
  }

  /**
   * Element process callback.
   */
  public static function processElement(array &$element, FormStateInterface $form_state, array &$complete_form) {
    $element['#tree'] = TRUE;

    $has_access = \Drupal::currentUser()
      ->hasPermission('administer field views dynamic field settings');
    $has_access_administer_entityqueue = \Drupal::currentUser()
      ->hasPermission('administer entityqueue');
    $optional_filters = $element['#default_value']['optional_filters'] ?? [];
    if ($optional_filters !== []) {
      $element['optional_filters_data'] = [
        '#type'  => 'details',
        '#open'  => TRUE,
        '#title' => t('Filters'),
      ];
      foreach ($optional_filters as $bundle => $type) {
        $default_value = self::optionalFilterDefault($type, $bundle, $element['#default_value']['optional_filters_data'][$type][$bundle] ?? NULL);

        $element['optional_filters_data'][$type][$bundle] = [
          '#type'               => 'entity_autocomplete',
          '#target_type'        => $type,
          '#title'              => t('Filter by %bundle', ['%bundle' => $bundle]),
          '#selection_handler'  => 'default',
          '#default_value'      => $default_value ?? '',
          '#selection_settings' => [
            'target_bundles' => [$bundle],
          ],
        ];

      }
    }

    $element['resource'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'select',
      '#required'           => TRUE,
      '#description'        => t('Select a JSON:API resource'),
      '#title'              => t('JSON:API Resource'),
      '#empty_option'       => t('- Select -'),
      '#options'            => self::getJsonApiResources(),
      '#default_value'      => $element['#default_value']['resource'] ?? '',
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
      '#attributes'         => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    $element['filters'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'textarea',
      '#title'              => t('JSON:API Fields'),
      '#placeholder'        => 'fields[node--vactory_news]=drupal_internal__nid,title,field_vactory_news_theme,field_vactory_media' . "\n" . 'fields[taxonomy_term--vactory_news_theme]=tid,name' . "\n" . 'fields[media--image]=name,thumbnail' . "\n" . 'fields[file--image]=filename,uri' . "\n" . 'include=field_vactory_news_theme,field_vactory_media,field_vactory_media.thumbnail' . "\n" . 'filter[category][condition][path]=field_vactory_news_theme.drupal_internal__tid' . "\n" . 'filter[category][condition][operator]=%3D  <- encoded "=" symbol' . "\n" . 'filter[category][condition][value]=3',
      '#description'        => t('Used to filter, paginate, sort and select which fields to return from the results. Enter each value per line'),
      '#default_value'      => self::lines($element['#default_value']['filters'] ?? ''),
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    $element['entity_queue'] = [
      '#disabled'           => !$has_access_administer_entityqueue,
      '#type'               => 'select',
      '#description'        => t('Use an already made queue or prefiltered one to load the nodes you need. <em>Choosing a queue will ignore the filters above.</em>'),
      '#title'              => t('Entity Queue'),
      '#empty_option'       => t('- Select -'),
      '#options'            => self::getEntityQueues(),
      '#default_value'      => $element['#default_value']['entity_queue'] ?? '',
      '#wrapper_attributes' => [
        'style' => $has_access_administer_entityqueue ? NULL : 'display:none',
      ],
      '#attributes'         => [
        'style' => $has_access_administer_entityqueue ? NULL : 'display:none',
        'id'    => 'field_json_api_entity_queue',
      ],
    ];

    $element['entity_queue_field_id'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'textfield',
      '#title'              => t('Entity Queue - Field ID'),
      '#placeholder'        => 'drupal_internal__nid',
      '#description'        => t('The selected entity queue will return IDs as a result. Use this field match against them. Example: drupal_internal__nid'),
      '#default_value'      => $element['#default_value']['entity_queue_field_id'] ?? '',
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
      '#states'             => [
        'required' => [
          ':input[id="field_json_api_entity_queue"]' => ['!value' => ''],
        ],
        'visible'  => [
          ':input[id="field_json_api_entity_queue"]' => ['!value' => ''],
        ],
      ],
    ];

    $element['vocabularies'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'checkboxes',
      '#title'              => t('Exposed Vocabularies'),
      '#description'        => t('Terms in these vocabularies will be exposed by the API.'),
      '#options'            => self::getVocabularyBundles(),
      '#default_value'      => $element['#default_value']['vocabularies'] ?? [],
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
      '#attributes'         => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    $uuid_service = \Drupal::service('uuid');

    $element['id'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'textfield',
      '#title'              => t('ID'),
      '#placeholder'        => 'drupal_internal__nid',
      '#description'        => t('A unique identifier. E.g vactory_news_latest_articles_filtred_by_annonce or vactory_news_list. This id is passed to hook_json_api_collection_alter'),
      '#default_value'      => $element['#default_value']['id'] ?? $uuid_service->generate(),
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    $element['cache_tags'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'textarea',
      '#title'              => t('Cache Tags'),
      '#placeholder'        => 'Cache tags',
      '#description'        => t('Related cache tags per line'),
      '#default_value'      => self::lines($element['#default_value']['cache_tags'] ?? ''),
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    $element['cache_contexts'] = [
      '#disabled'           => !$has_access,
      '#type'               => 'textarea',
      '#title'              => t('Cache Contexts'),
      '#placeholder'        => 'Cache Contexts',
      '#description'        => t('Related cache contexts per line'),
      '#default_value'      => self::lines($element['#default_value']['cache_contexts'] ?? ''),
      '#wrapper_attributes' => [
        'style' => $has_access ? NULL : 'display:none',
      ],
    ];

    return $element;
  }

  /**
   * Form element validate callback.
   */
  public static function validateElement(&$element, FormStateInterface $form_state, &$form) {
    if ($element['#required'] && $element['#value'] == '_none') {
      $form_state->setError($element, t('@name field is required.', ['@name' => $element['#title']]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function valueCallback(&$element, $input, FormStateInterface $form_state) {
    if ($input !== FALSE && $input !== NULL && isset($input['filters']) && !empty($input['filters'])) {
      $input['filters'] = array_map('trim', explode("\n", $input['filters']));
    }
    return is_array($input) ? self::keepLockedSettings($input, $element['#default_value'] ?? []) : $element['#default_value'];
  }

  /**
   * Keeps the settings that the account may not change (Redmine #73134).
   *
   * The settings that decide the query are hidden from an account without
   * "administer field views dynamic field settings" (the entity queue without
   * "administer entityqueue"): a value sent for them is ignored, the value of
   * the field (or of the template) is kept. Their form elements are disabled
   * for the same reason.
   *
   * @param array $input
   *   The values sent.
   * @param array $default
   *   The value of the field, completed by the settings of the template.
   *
   * @return array
   *   The values sent, with the locked settings of the default value.
   */
  protected static function keepLockedSettings(array $input, array $default): array {
    $account = \Drupal::currentUser();
    $locked = $account->hasPermission('administer field views dynamic field settings') ? [] : self::LOCKED_SETTINGS;
    if (!$account->hasPermission('administer entityqueue')) {
      $locked[] = 'entity_queue';
    }
    foreach ($locked as $key) {
      if (array_key_exists($key, $default)) {
        $input[$key] = $default[$key];
      }
      else {
        unset($input[$key]);
      }
    }
    return $input;
  }

  /**
   * The entity queue list to use in options.
   *
   * @return array
   *   The entity queue list.
   */
  protected static function getEntityQueues(): array {
    $options = [];
    $storage = \Drupal::entityTypeManager()->getStorage('entity_queue');

    $queue_ids = $storage->getQuery()
      ->condition('status', TRUE)
      ->accessCheck(FALSE)
      ->execute();

    $queues = $storage->loadMultiple($queue_ids);

    foreach ($queues as $queue) {
      $options[$queue->id()] = $queue->label();
    }

    return $options;
  }

  /**
   * A stored value as text, one item per line.
   *
   * @param array|string|null $value
   *   The stored value: a list, a string, or nothing for a new widget.
   *
   * @return string
   *   The items, one per line.
   */
  protected static function lines($value): string {
    return is_array($value) ? implode("\n", $value) : (string) $value;
  }

  /**
   * The taxonomy terms bundle list to use in checkboxes options.
   *
   * @return array
   *   The taxonomy terms bundle list.
   */
  protected static function getVocabularyBundles(): array {
    $bundle_options = [];
    $bundles = \Drupal::service('entity_type.bundle.info')
      ->getBundleInfo('taxonomy_term');
    foreach ($bundles as $bundle_id => $bundle) {
      $bundle_options[$bundle_id] = $bundle['label'];
    }

    return $bundle_options;
  }

  /**
   * The json:api resources list to use in options.
   *
   * @return array
   *   The enabled json:api resources list.
   */
  protected static function getJsonApiResources(): array {
    $options = [];

    /** @var \Drupal\jsonapi_extras\ResourceType\ConfigurableResourceType[] $resource_types */
    $resource_types = \Drupal::service('jsonapi.resource_type.repository')
      ->all();
    foreach ($resource_types as $resource_type) {
      if ($resource_type instanceof ConfigurableResourceType) {
        /** @var \Drupal\jsonapi_extras\Entity\JsonapiResourceConfig $resource_config */
        $resource_config = $resource_type->getJsonapiResourceConfig();

        if ($resource_config->get('disabled')) {
          continue;
        }
        $options[$resource_type->getTypeName()] = $resource_type->getTypeName();
      }
    }

    return $options;
  }

  /**
   * The entity selected in an optional filter, if it belongs to the filter.
   *
   * The id comes from the value given to the form. The entity is shown only
   * when it is of the type and bundle declared by the widget, and when the
   * account can see it.
   *
   * @param string $type
   *   The entity type declared by the widget.
   * @param string $bundle
   *   The bundle declared by the widget.
   * @param mixed $id
   *   The id of the selected entity, from the value.
   *
   * @return \Drupal\Core\Entity\EntityInterface|null
   *   The entity, or NULL.
   */
  protected static function optionalFilterDefault(string $type, string $bundle, $id): ?EntityInterface {
    if (empty($id) || !is_scalar($id)) {
      return NULL;
    }
    $entity = self::getEntityStorage($type)->load($id);
    if (!$entity || $entity->bundle() !== $bundle || !$entity->access('view')) {
      return NULL;
    }
    return $entity;
  }

  /**
   * Get Entity Storage.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   entity storage interface.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  protected static function getEntityStorage($entity_type) {
    return \Drupal::entityTypeManager()->getStorage($entity_type);
  }

}
