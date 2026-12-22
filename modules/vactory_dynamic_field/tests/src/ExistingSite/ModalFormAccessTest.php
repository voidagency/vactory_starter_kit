<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The dynamic field modal is for the people who edit content.
 *
 * @group vactory_dynamic_field
 */
class ModalFormAccessTest extends ExistingSiteBase {

  /**
   * Path of the modal, with the parameter it requires.
   */
  private const MODAL = 'admin/config/modal_form';

  /**
   * A visitor is refused, a webmaster opens the modal.
   */
  public function testModalAccess(): void {
    $options = ['query' => ['field_id' => 'field_vactory_component']];
    $this->drupalGet(self::MODAL, $options);
    $this->assertSession()->statusCodeEquals(403);

    $editor = $this->createUser();
    $editor->addRole('webmaster');
    $editor->save();
    $this->drupalLogin($editor);
    $this->drupalGet(self::MODAL, $options);
    $this->assertSession()->statusCodeEquals(200);
  }

}
