<?php

namespace Drupal\Tests\vactory_decoupled_webform\ExistingSite;

use Drupal\Core\Serialization\Yaml;
use Drupal\webform\Entity\Webform;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Conditional states in the JSON schema served to the webform front.
 *
 * @group vactory_decoupled_webform
 */
class WebformStatesSchemaTest extends ExistingSiteBase {

  /**
   * Returns the schema of a webform built from the given elements.
   */
  protected function schemaFor(array $elements): array {
    $webform = Webform::create([
      'id' => 'test_states_' . strtolower($this->randomMachineName(8)),
      'title' => 'States test',
      'elements' => Yaml::encode($elements),
    ]);
    $webform->save();
    $this->markEntityForCleanup($webform);
    return \Drupal::service('vactory.webform.normalizer')->normalize($webform->id());
  }

  /**
   * States: "and", "or", "xor", unknown selectors and layout elements.
   */
  public function testStates(): void {
    $schema = $this->schemaFor([
      'first' => ['#type' => 'textfield', '#title' => 'First'],
      'choices' => [
        '#type' => 'checkboxes',
        '#title' => 'Choices',
        '#options' => ['a' => 'A', 'b' => 'B'],
      ],
      'and_field' => [
        '#type' => 'textfield',
        '#title' => 'And',
        '#states' => [
          'visible' => [
            ':input[name="first"]' => ['filled' => TRUE],
            ':input[name="choices[a]"]' => ['checked' => TRUE],
            '.not-an-input' => ['checked' => TRUE],
          ],
          'required' => [
            ':input[name="first"]' => ['value' => 'yes'],
          ],
        ],
      ],
      'or_field' => [
        '#type' => 'textfield',
        '#title' => 'Or',
        '#states' => [
          'visible' => [
            [':input[name="first"]' => ['value' => 'x']],
            'or',
            [':input[name="choices[b]"]' => ['checked' => TRUE]],
          ],
        ],
      ],
      'xor_field' => [
        '#type' => 'textfield',
        '#title' => 'Xor',
        '#states' => [
          'invisible' => [
            [':input[name="first"]' => ['empty' => TRUE]],
            'xor',
            ['.not-an-input' => ['checked' => TRUE]],
            'xor',
            [':input[name="choices[a]"]' => ['unchecked' => TRUE]],
          ],
        ],
      ],
      'box' => [
        '#type' => 'fieldset',
        '#title' => 'Box',
        '#states' => [
          'visible' => [
            ':input[name="first"]' => ['filled' => TRUE],
          ],
        ],
        'inner' => ['#type' => 'textfield', '#title' => 'Inner'],
      ],
    ]);

    $this->assertSame([
      'visible' => [
        'operator' => 'and',
        'checks' => [
          ['element' => 'first', 'operator' => 'filled', 'value' => TRUE],
          ['element' => 'choices', 'operator' => 'checked', 'value' => 'a'],
        ],
      ],
      'required' => [
        'operator' => 'and',
        'checks' => [
          ['element' => 'first', 'operator' => 'value', 'value' => 'yes'],
        ],
      ],
    ], $schema['and_field']['states']);

    $this->assertSame([
      'visible' => [
        'operator' => 'or',
        'checks' => [
          ['element' => 'first', 'operator' => 'value', 'value' => 'x'],
          ['element' => 'choices', 'operator' => 'checked', 'value' => 'b'],
        ],
      ],
    ], $schema['or_field']['states']);

    $this->assertSame([
      'invisible' => [
        'operator' => 'xor',
        'checks' => [
          ['element' => 'first', 'operator' => 'empty', 'value' => TRUE],
          ['element' => 'choices', 'operator' => 'unchecked', 'value' => 'a'],
        ],
      ],
    ], $schema['xor_field']['states']);

    $this->assertSame([
      'visible' => [
        'operator' => 'and',
        'checks' => [
          ['element' => 'first', 'operator' => 'filled', 'value' => TRUE],
        ],
      ],
    ], $schema['box']['states']);
  }

}
