<?php

namespace Drupal\Tests\vactory_cross_content\ExistingSite;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Vocabulary;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Cross content of a node without terms, on a type with a taxonomy field.
 *
 * The block view keeps its term filter with an empty list. When the view has
 * fewer results than wanted, vactory_cross_content completes it with other
 * nodes, excluding the terms of the filter: an empty "NOT IN" made the page
 * answer 500.
 *
 * Redmine #72014.
 *
 * @group vactory_cross_content
 */
class CrossContentWithoutTermsTest extends ExistingSiteBase {

  /**
   * The cross content view of a node without terms is completed, no error.
   */
  public function testNodeWithoutTermsIsCompleted(): void {
    $suffix = strtolower($this->randomMachineName(6));
    $vocabulary = Vocabulary::create([
      'vid' => 'vcc_' . $suffix,
      'name' => 'VCC ' . $suffix,
    ]);
    $vocabulary->save();
    $this->markEntityForCleanup($vocabulary);

    $type = NodeType::create([
      'type' => 'vcc_' . $suffix,
      'name' => 'VCC ' . $suffix,
    ]);
    $type->save();
    $this->markEntityForCleanup($type);

    $storage = FieldStorageConfig::create([
      'field_name' => 'field_vcc_' . $suffix,
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'taxonomy_term'],
    ]);
    // Deleting the node type deletes its field, then this storage.
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $type->id(),
      'settings' => [
        'handler_settings' => [
          'target_bundles' => [$vocabulary->id() => $vocabulary->id()],
        ],
      ],
    ])->save();

    $type->setThirdPartySetting('vactory_cross_content', 'enabling', 1);
    $type->setThirdPartySetting('vactory_cross_content', 'taxonomy_field', 'field_vcc_' . $suffix);
    $type->setThirdPartySetting('vactory_cross_content', 'nombre_elements', 3);
    $type->save();

    // The current node and two others: the view has 2 results for 3 wanted,
    // so it is completed; the only node left is the current one.
    $current = $this->createNode([
      'type' => $type->id(),
      'title' => 'VCC current',
      'status' => 1,
    ]);
    $others = [];
    foreach (['VCC other 1', 'VCC other 2'] as $title) {
      $others[] = (int) $this->createNode([
        'type' => $type->id(),
        'title' => $title,
        'status' => 1,
      ])->id();
    }

    $view = \Drupal::service('vactory_cross_content.manager')->getCrossContentView($type, $current, [
      'view_mode' => 'default',
      'view_options' => ['default_options' => []],
      'display_mode' => 'teaser',
      'nombre_elements' => 3,
    ]);
    $this->assertIsObject($view);
    $view->execute();

    $nids = array_map(
      static fn($row) => (int) (isset($row->_entity) ? $row->_entity->id() : $row->nid),
      $view->result
    );
    sort($nids);
    sort($others);
    // The two others, once each; never the current node.
    $this->assertSame($others, $nids);
    $this->assertNotContains((int) $current->id(), $nids);
  }

}
