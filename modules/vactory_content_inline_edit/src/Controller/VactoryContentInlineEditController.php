<?php

namespace Drupal\vactory_content_inline_edit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\vactory_dynamic_field\WidgetsManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\ParagraphInterface;
use Drupal\vactory_content_inline_edit\WidgetDataUpdater;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Drupal\Component\Serialization\Json;

/**
 * The VactoryContentFeedbackController class.
 */
class VactoryContentInlineEditController extends ControllerBase {

  /**
   * Number of pages loaded at once when listing the editable pages.
   */
  private const LOAD_BATCH = 50;

  /**
   * Constructs the controller.
   */
  public function __construct(
    protected WidgetsManagerInterface $widgetsManager,
    protected WidgetDataUpdater $widgetDataUpdater,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_dynamic_field.vactory_provider_manager'),
      $container->get('vactory_content_inline_edit.widget_data_updater'),
    );
  }

  /**
   * Get nodes.
   */
  public function index(Request $request) {
    $page = $request->query->get('page', 1);
    // You can adjust this as needed.
    $limit = 10;

    // Optional node ID for filtering.
    $nodeId = $request->query->get('node_id');

    $nodes = $this->fetchNodes($page, $limit, $nodeId);

    $pageData = [];
    foreach ($nodes as $node) {
      $pageData[] = $this->formatNodeData($node);
    }

    return new JsonResponse($pageData);
  }

  /**
   * Get nodes using pagination.
   */
  public function getPaginatedNodeData($page, $nodeId = NULL, $num_per_page = 10) {
    $nodes = $this->fetchNodes($page, $num_per_page, $nodeId);

    $formattedData = [];
    foreach ($nodes as $node) {
      $formattedData[] = $this->formatNodeData($node);
    }

    return $formattedData;
  }

  /**
   * Fetch the pages the current user may update.
   *
   * The pages the user may not update are left out before the pagination.
   */
  private function fetchNodes($page = 1, $limit = 10, $nodeId = NULL) {
    $query = $this->entityTypeManager()->getStorage('node')->getQuery()
      ->accessCheck(TRUE)
      ->condition('type', 'vactory_page')
      ->sort('nid');

    if ($nodeId) {
      $query->condition('nid', $nodeId);
    }

    // Ensure the page is at least 1 and calculate offset accordingly.
    $offset = (max((int) $page, 1) - 1) * $limit;
    $nodes = new \LimitIterator($this->editableNodes(array_values($query->execute())), $offset, $limit);
    return iterator_to_array($nodes);
  }

  /**
   * Yields the given pages the current user may update, loaded by batches.
   */
  private function editableNodes(array $nids): \Generator {
    $storage = $this->entityTypeManager()->getStorage('node');
    foreach (array_chunk($nids, self::LOAD_BATCH) as $batch) {
      foreach ($storage->loadMultiple($batch) as $nid => $node) {
        if ($node->access('update')) {
          yield $nid => $node;
        }
      }
    }
  }

  /**
   * Format nodes data.
   */
  private function formatNodeData($node) {
    $formattedNodeData = [
      'nodeId' => $node->id(),
      'title' => $node->getTitle(),
      'paragraphs' => [],
    ];

    if ($node->hasField('field_vactory_paragraphs')) {
      $paragraphsData = $node->get('field_vactory_paragraphs')->getValue();
      foreach ($paragraphsData as $paragraphData) {
        $paragraph = Paragraph::load($paragraphData['target_id']);
        if ($paragraph && $paragraph->hasField('field_vactory_component') && $paragraph->bundle() == 'vactory_component') {
          $vactoryComponents = $paragraph->field_vactory_component->getValue();
          foreach ($vactoryComponents as $component) {
            $widgetData = Json::decode($component['widget_data']);
            $widgetId = $component['widget_id'];

            // Fetch the widget configuration.
            $widgetConfig = $this->widgetsManager->loadSettings($widgetId);

            // Now combine $widgetData with $widgetConfig.
            $formattedData = $this->formatWidgetData($widgetData, $widgetConfig, $paragraphData['target_id']);
            $formattedData['type'] = 'vactory_component';
            $formattedNodeData['paragraphs'][] = $formattedData;
          }
        }
        if ($paragraph && $paragraph->bundle() == 'vactory_paragraph_multi_template') {
          $formattedNodeData['paragraphs'][] = [
            'paragraphId' => $paragraphData['target_id'],
            'type' => 'vactory_paragraph_multi_template',
            'title' => $paragraph->get('field_vactory_title')->value ?? '',
            'introduction' => $paragraph->get('field_paragraph_introduction')->value ?? '',
          ];
        }
      }
    }

    return $formattedNodeData;
  }

  /**
   * Save DF changes.
   */
  public function saveChanges(Request $request) {
    $content = Json::decode($request->getContent());
    $content = is_array($content) ? $content : [];

    $error = $this->checkSaveRequest($content);
    if ($error) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $error[1],
      ], $error[0]);
    }

    $paragraph = $this->entityTypeManager()->getStorage('paragraph')->load($content['paragraphId']);
    $widget = $paragraph->get('field_vactory_component')->first()->getValue();
    $widgetData = Json::decode($widget['widget_data'] ?? '');
    $settings = $this->widgetsManager->loadSettings($widget['widget_id']);
    try {
      $widgetData = $this->widgetDataUpdater->update(is_array($widgetData) ? $widgetData : [], $content['updatedData'], is_array($settings) ? $settings : []);
    }
    catch (\InvalidArgumentException | AccessDeniedHttpException $e) {
      return new JsonResponse([
        'success' => FALSE,
        'message' => $e->getMessage(),
      ], $e instanceof AccessDeniedHttpException ? 403 : 400);
    }

    $paragraph->get('field_vactory_component')->setValue([
      [
        'widget_id' => $widget['widget_id'],
        'widget_data' => Json::encode($widgetData),
      ],
    ]);
    $paragraph->save();

    return new JsonResponse([
      'success' => TRUE,
      'message' => 'Node and Paragraphs updated',
    ]);
  }

  /**
   * Checks a save request.
   *
   * @param array $content
   *   The decoded request body.
   *
   * @return array|null
   *   The status code and the message of the error, NULL when the request may
   *   be saved: the user may update the node, and the paragraph is one of its
   *   inline editable paragraphs.
   */
  private function checkSaveRequest(array $content): ?array {
    if (empty($content['nodeId']) || !is_array($content['updatedData'] ?? NULL)) {
      return [400, 'Missing data'];
    }
    $node = $this->entityTypeManager()->getStorage('node')->load($content['nodeId']);
    $paragraph = empty($content['paragraphId']) ? NULL : $this->entityTypeManager()->getStorage('paragraph')->load($content['paragraphId']);

    return match (TRUE) {
      !$node instanceof NodeInterface => [400, 'Node not found'],
      !$this->isInlineEditable($paragraph) => [404, 'Paragraph not found'],
      !$this->canSave($node, $paragraph) => [403, 'Access denied'],
      default => NULL,
    };
  }

  /**
   * Whether the entity is a paragraph holding a dynamic field.
   */
  private function isInlineEditable($paragraph): bool {
    return $paragraph instanceof ParagraphInterface
      && $paragraph->hasField('field_vactory_component')
      && !$paragraph->get('field_vactory_component')->isEmpty();
  }

  /**
   * Whether the user may update the node, and the paragraph is one of its.
   */
  private function canSave(NodeInterface $node, ParagraphInterface $paragraph): bool {
    return $node->access('update') && $this->nodeHasParagraph($node, $paragraph);
  }

  /**
   * Whether the paragraph is one of the paragraphs of the node.
   */
  private function nodeHasParagraph(NodeInterface $node, ParagraphInterface $paragraph): bool {
    if (!$node->hasField('field_vactory_paragraphs')) {
      return FALSE;
    }
    $ids = array_column($node->get('field_vactory_paragraphs')->getValue(), 'target_id');
    return in_array((string) $paragraph->id(), array_map('strval', $ids), TRUE);
  }

  /**
   * Format DF Data.
   */
  private function formatWidgetData($widgetData, $widgetConfig, $paragraphId) {
    $formattedData = [];
    $formattedData["paragraphId"] = $paragraphId;
    $formattedData["screenshot"] = $widgetConfig['screenshot'];
    $formattedData["name"] = $widgetConfig["name"];

    // Process regular fields.
    foreach ($widgetData as $key => $fieldGroup) {
      if ($key === 'extra_field') {
        // Process extra fields.
        foreach ($fieldGroup as $extraFieldName => $extraFieldValue) {
          if (str_starts_with($extraFieldName, 'group_')) {
            foreach ($extraFieldValue as $sub_key => $sub_value) {
              if ($sub_key == 'g_title') {
                continue;
              }
              $extraFieldConfig = $widgetConfig['extra_fields'][$extraFieldName][$sub_key];
              $processedField = $this->processField($sub_value, $extraFieldConfig);
              if ($processedField) {
                $formattedData["elements"]["extra_fields"][$extraFieldName][$sub_key] = $processedField;
              }
            }
          }
          else {
            $extraFieldConfig = $widgetConfig['extra_fields'][$extraFieldName];
            $processedField = $this->processField($extraFieldValue, $extraFieldConfig);
            if ($processedField) {
              $formattedData["elements"]["extra_fields"][$extraFieldName] = $processedField;
            }
          }
        }
      }
      elseif (is_numeric($key) && is_array($fieldGroup)) {
        // Process regular field groups (indexed numerically).
        foreach ($fieldGroup as $fieldName => $fieldValue) {
          if (str_starts_with($fieldName, 'group_')) {
            foreach ($fieldValue as $sub_key => $sub_value) {
              if ($sub_key == 'g_title') {
                continue;
              }
              $fieldConfig = $widgetConfig['fields'][$fieldName][$sub_key] ?? NULL;
              if ($fieldConfig) {
                $processedField = $this->processField($sub_value, $fieldConfig);
              }
              if ($processedField) {
                $formattedData["elements"]["components"][$key][$fieldName][$sub_key] = $processedField;
              }
            }
          }
          else {
            $fieldConfig = $widgetConfig['fields'][$fieldName] ?? NULL;
            if ($fieldConfig) {
              $processedField = $this->processField($fieldValue, $fieldConfig);
            }
            if ($processedField) {
              $formattedData["elements"]["components"][$key][$fieldName] = $processedField;
            }
          }
        }
      }
    }
    return $formattedData;
  }

  /**
   * Normalize fields based on type.
   */
  private function processField($fieldValue, $fieldConfig) {
    if (!isset($fieldConfig['type'])) {
      return NULL;
    }
    switch ($fieldConfig['type']) {
      case 'text':
        return [
          'type' => 'text',
          'value' => $fieldValue,
          'label' => $fieldConfig['label'],
        ];

      case 'textarea':
        return [
          'type' => 'textarea',
          'value' => $fieldValue,
          'label' => $fieldConfig['label'],
        ];

      case 'text_format':
        return $this->processFormattedText($fieldValue, $fieldConfig);

      case 'remote_video':
      case 'image':
      case 'video':
      case 'file':
        return $this->processMediaField($fieldValue, $fieldConfig);

      case 'url_extended':
        return $this->processUrlExtendedField($fieldValue, $fieldConfig);
    }

    return NULL;
  }

  /**
   * Normalize formatted text.
   */
  private function processFormattedText($formattedText, $fieldConfig) {
    return [
      'type' => 'text_format',
      'label' => $fieldConfig['label'],
      'value' => $formattedText['value'],
      'format' => $formattedText['format'],
    ];
  }

  /**
   * Normalize media field.
   */
  private function processMediaField($imageField, $fieldConfig) {
    if (is_array($imageField)) {
      $image_data = reset($imageField);
      $mid = $image_data['selection'][0]['target_id'] ?? NULL;
    }
    else {
      $mid = $imageField;
    }

    return [
      'type' => $fieldConfig['type'],
      'label' => $fieldConfig['label'],
      'mid' => $mid,
    ];
  }

  /**
   * Normalize url extended.
   */
  private function processUrlExtendedField($urlField, $fieldConfig) {
    return [
      'type' => 'url_extended',
      'label' => $fieldConfig['label'],
      "title" => $urlField['title'],
      'url' => $urlField['url'],
    ];
  }

}
