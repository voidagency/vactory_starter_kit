<?php

namespace Drupal\Tests\vactory_cross_content\ExistingSite;

use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\field\Entity\FieldConfig;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Vactory::createVccField() on a content type without default displays.
 *
 * Enabling cross content on a content type calls createVccField(). On a type
 * without default form or view display, it created the display without
 * keeping it, then called setComponent() on NULL (Redmine #72174).
 *
 * @group vactory_cross_content
 */
class CreateVccFieldTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_cross_content'];

  /**
   * The field and both default displays are created, with the field.
   */
  public function testTypeWithoutDefaultDisplays(): void {
    $bundle = 'vcc_' . strtolower($this->randomMachineName(6));
    $type = NodeType::create(['type' => $bundle, 'name' => 'VCC ' . $bundle]);
    $type->save();
    $this->markEntityForCleanup($type);
    $this->assertNull(EntityFormDisplay::load("node.$bundle.default"));
    $this->assertNull(EntityViewDisplay::load("node.$bundle.default"));

    \Drupal::service('vactory')->createVccField($bundle, 'field_contenu_lie');

    $this->assertNotNull(FieldConfig::loadByName('node', $bundle, 'field_contenu_lie'));
    $form_display = EntityFormDisplay::load("node.$bundle.default");
    $this->assertNotNull($form_display);
    $this->assertSame('options_select', $form_display->getComponent('field_contenu_lie')['type'] ?? NULL);
    $view_display = EntityViewDisplay::load("node.$bundle.default");
    $this->assertNotNull($view_display);
    $this->assertSame('hidden', $view_display->getComponent('field_contenu_lie')['label'] ?? NULL);
  }

  /**
   * Existing displays keep their components and receive the field.
   */
  public function testTypeWithDefaultDisplays(): void {
    $bundle = 'vcc_' . strtolower($this->randomMachineName(6));
    $type = NodeType::create(['type' => $bundle, 'name' => 'VCC ' . $bundle]);
    $type->save();
    $this->markEntityForCleanup($type);
    $values = [
      'targetEntityType' => 'node',
      'bundle' => $bundle,
      'mode' => 'default',
      'status' => TRUE,
    ];
    EntityFormDisplay::create($values)->setComponent('title', ['type' => 'string_textfield'])->save();
    EntityViewDisplay::create($values)->save();

    \Drupal::service('vactory')->createVccField($bundle, 'field_contenu_lie');

    $form_display = EntityFormDisplay::load("node.$bundle.default");
    $this->assertNotNull($form_display->getComponent('title'));
    $this->assertSame('options_select', $form_display->getComponent('field_contenu_lie')['type'] ?? NULL);
    $this->assertNotNull(EntityViewDisplay::load("node.$bundle.default")->getComponent('field_contenu_lie'));
  }

}
