<?php

namespace Drupal\vactory_content_inline_edit\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\ParagraphInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Drupal\Component\Serialization\Json;

/**
 * The VactoryContentFeedbackController class.
 */
class VactoryContentInlineEditController extends ControllerBase {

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
   */
  private function fetchNodes($page = 1, $limit = 10, $nodeId = NULL) {
    $storage = $this->entityTypeManager()->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', 'vactory_page');

    if ($nodeId) {
      $query->condition('nid', $nodeId);
    }

    // Ensure the page is at least 1 and calculate offset accordingly.
    $page = max($page, 1);
    $offset = ($page - 1) * $limit;
    $nids = $query->range($offset, $limit)->accessCheck(TRUE)->execute();

    return array_filter($storage->loadMultiple($nids), static fn (NodeInterface $node) => $node->access('update'));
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
            $widgetConfig = \Drupal::service('vactory_dynamic_field.vactory_provider_manager')->loadSettings($widgetId);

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
    $widgetData = Json::decode($widget['widget_data'] ?? '') ?: [];
    $updatedData = $content['updatedData'];

    // Update extra fields.
    if (is_array($updatedData['extra_fields'] ?? NULL)) {
      $widgetData['extra_field'] = $this->mergeFields($widgetData['extra_field'] ?? [], $updatedData['extra_fields']);
    }

    // Update numbered components.
    if (is_array($updatedData['components'] ?? NULL)) {
      foreach ($updatedData['components'] as $componentIndex => $componentFields) {
        if (is_array($componentFields)) {
          $widgetData[$componentIndex] = $this->mergeFields($widgetData[$componentIndex] ?? [], $componentFields);
        }
      }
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
   * Merges the submitted values of fields into the stored ones.
   */
  private function mergeFields(array $stored, array $submitted): array {
    foreach ($submitted as $fieldName => $fieldValue) {
      // Url extended.
      if (isset($fieldValue['url']) && isset($fieldValue['title'])) {
        $stored[$fieldName]['title'] = $fieldValue['title'];
        $stored[$fieldName]['url'] = $fieldValue['url'];
      }
      // text_format.
      elseif (isset($fieldValue['format'])) {
        $stored[$fieldName]['value'] = $fieldValue['value'];
      }
      else {
        $stored[$fieldName] = $fieldValue;
      }
    }
    return $stored;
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
