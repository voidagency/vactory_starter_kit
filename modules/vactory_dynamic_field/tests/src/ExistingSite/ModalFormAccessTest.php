<?php

namespace Drupal\Tests\vactory_dynamic_field\ExistingSite;

use Drupal\Core\Url;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The dynamic field modal is for the people who edit content.
 *
 * @group vactory_dynamic_field
 */
class ModalFormAccessTest extends ExistingSiteBase {

  /**
   * Query of the "Choose template" link of a paragraph "Template".
   *
   * The parameters the widget puts in the link (VactoryDynamicWidget).
   */
  private const QUERY = [
    'field_id' => 'field_vactory_component',
    'field_name' => 'field_vactory_component',
    'field_bundle' => 'vactory_component',
    'entity_type_id' => 'paragraph',
    'cardinality' => 1,
  ];

  /**
   * A visitor is refused, in GET and in POST.
   */
  public function testVisitorIsRefused(): void {
    $this->drupalGet('admin/config/modal_form', ['query' => self::QUERY]);
    $this->assertSession()->statusCodeEquals(403);

    $url = Url::fromRoute('vactory_dynamic_field.open_modal_form', [], [
      'query' => self::QUERY + ['_wrapper_format' => 'drupal_ajax'],
    ])->setAbsolute()->toString();
    $this->getSession()->getDriver()->getClient()->request('POST', $url, [
      'dialogOptions' => ['data' => '{}'],
    ]);
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * A webmaster opens the modal: the templates to choose from.
   */
  public function testWebmasterOpensTheModal(): void {
    $editor = $this->createUser();
    $editor->addRole('webmaster');
    $editor->save();
    $this->drupalLogin($editor);
    $this->drupalGet('admin/config/modal_form', ['query' => self::QUERY]);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('openDialog');
    $this->assertSession()->responseContains('dynamic-field-modal-form');
  }

}
