<?php

namespace Drupal\vactory_anchor;

use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\Component\Utility\Html;

/**
 * Builds the anchor menu links of a node from its paragraphs.
 *
 * @package Drupal\vactory_anchor
 */
trait AnchorMenuTrait {

  /**
   * Get node paragraphs formatted.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return array
   *   An array representing the formatted data for anchor.
   */
  public function getNodeParagraphs(NodeInterface $node) {
    $menu_links = [];
    foreach ($this->getAnchorParagraphFields($node) as $field_name) {
      foreach ($node->get($field_name)->getValue() as $element) {
        $paragraph_entity = Paragraph::load($element['target_id']);
        // A paragraph deleted while the node kept its reference: no anchor
        // for it (Redmine #73648).
        if (!$paragraph_entity) {
          continue;
        }
        $link = $this->getParagraphAnchorLink($paragraph_entity, $node);
        if ($link) {
          $menu_links[] = $link;
        }
      }
    }

    return $menu_links;
  }

  /**
   * Returns the fields of a node that reference paragraphs.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The node.
   *
   * @return string[]
   *   The field names.
   */
  protected function getAnchorParagraphFields(NodeInterface $node): array {
    $field_definitions = \Drupal::service('entity_field.manager')
      ->getFieldDefinitions('node', $node->bundle());
    $fields = [];
    foreach ($field_definitions as $field_name => $definition) {
      if (
        $definition->getType() == 'entity_reference_revisions' &&
        $definition->getSettings()['target_type'] == 'paragraph' &&
        $node->hasField($field_name)
      ) {
        $fields[] = $field_name;
      }
    }
    return $fields;
  }

  /**
   * Returns the anchor link of a paragraph, NULL when it is not shown.
   *
   * @param \Drupal\paragraphs\Entity\Paragraph $paragraph_entity
   *   The paragraph referenced by the node.
   * @param \Drupal\node\NodeInterface $node
   *   The node, in the language of the page.
   *
   * @return array|null
   *   The link: id and label.
   */
  protected function getParagraphAnchorLink(Paragraph $paragraph_entity, NodeInterface $node): ?array {
    $langcode = $node->language()->getId();
    // Fall back to the available (untranslated) paragraph when the node
    // language has no translation, instead of throwing 'Invalid translation
    // language'.
    $p = $paragraph_entity->hasTranslation($langcode)
      ? $paragraph_entity->getTranslation($langcode)
      : $paragraph_entity->getUntranslated();
    $title = NULL;
    $display = FALSE;
    if ($p->hasField('field_titre_ancre')) {
      $display = (bool) $p->field_vactory_flag_2->value;
      $title = !empty($p->get('field_titre_ancre')->getValue())
        ? $p->get('field_titre_ancre')->value
        : $p->field_vactory_title->value;
    }
    $identifier = $p->get('paragraph_identifier')->value;
    if ($identifier == NULL) {
      $identifier = Html::cleanCssIdentifier($title . '-' . $p->id());
    }

    $hidden_in_en = $p->hasField('paragraph_hide_en')
      && !empty($p->paragraph_hide_en->value)
      && $langcode == 'en';
    if (!$display || $hidden_in_en) {
      return NULL;
    }
    return [
      'id'    => strtolower($identifier),
      'label' => $title,
    ];
  }

}
