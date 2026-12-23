<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\vactory_decoupled\Element\JsonApiCollectionElement;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The value of an optional filter shows only an entity the widget allows.
 *
 * The selected entity of an optional filter comes from the value given to
 * the form. It is shown only when it is of the bundle declared by the widget
 * and when the account can see it (Redmine #73078).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonApiCollectionOptionalFilterValueTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'taxonomy',
    'file',
    'serialization',
    'jsonapi',
    'entityqueue',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('taxonomy_term');
    $this->installConfig(['system', 'user']);
    // The visitor reads published content, as on the sites.
    user_role_grant_permissions('anonymous', ['access content']);
    Vocabulary::create(['vid' => 'themes', 'name' => 'Themes'])->save();
    Vocabulary::create(['vid' => 'other', 'name' => 'Other'])->save();
  }

  /**
   * Returns the default value of the optional filter "themes".
   *
   * @param mixed $id
   *   The id of the selected term, in the value given to the form.
   *
   * @return mixed
   *   The default value of the autocomplete of the filter.
   */
  private function optionalFilterDefault($id) {
    $element = [
      '#parents' => ['collection'],
      '#default_value' => [
        // Declared by the widget settings.
        'optional_filters' => ['themes' => 'taxonomy_term'],
        // From the value given to the form.
        'optional_filters_data' => ['taxonomy_term' => ['themes' => $id]],
      ],
    ];
    $form = [];
    $element = JsonApiCollectionElement::processElement($element, new FormState(), $form);
    return $element['optional_filters_data']['taxonomy_term']['themes']['#default_value'];
  }

  /**
   * A term of the declared vocabulary, visible to the account, is shown.
   */
  public function testTermOfTheFilterIsShown(): void {
    $term = Term::create(['vid' => 'themes', 'name' => 'Economy']);
    $term->save();
    $this->assertSame($term->id(), $this->optionalFilterDefault($term->id())->id());
  }

  /**
   * A term of another vocabulary is not shown.
   */
  public function testTermOfAnotherVocabularyIsNotShown(): void {
    $term = Term::create(['vid' => 'other', 'name' => 'Not in the filter']);
    $term->save();
    $this->assertSame('', $this->optionalFilterDefault($term->id()));
  }

  /**
   * A term the account cannot see is not shown.
   */
  public function testTermTheAccountCannotSeeIsNotShown(): void {
    $term = Term::create(['vid' => 'themes', 'name' => 'Draft', 'status' => 0]);
    $term->save();
    $this->assertSame('', $this->optionalFilterDefault($term->id()));
  }

  /**
   * No selection, no entity.
   */
  public function testNoSelection(): void {
    $this->assertSame('', $this->optionalFilterDefault(NULL));
    $this->assertSame('', $this->optionalFilterDefault(['1']));
  }

}
