<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Form\FormAjaxException;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Removing or adding a component of a multiple widget keeps the chosen order.
 *
 * In the modal of a multiple widget, the order of the components is chosen
 * by their weights (components[i][_weight]). "Remove" renumbered the weights
 * by the position of the components: the order chosen before the click was
 * lost, without a message (Redmine #73136).
 *
 * The requests are the ones the browser sends: the modal opened with the
 * data of the field (dialogOptions), then the AJAX submit of a button with
 * the values of the modal, then the AJAX response built by the callback of
 * the button.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ModalFormRemoveComponentTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The multiple widget of vactory_dynamic_field_preview_test.
   */
  const WIDGET = 'vactory_dynamic_field_preview_test:multiple';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'vactory_dynamic_field',
      'vactory_dynamic_field_preview_test',
    ]);
  }

  /**
   * Weights unchanged: "Remove" keeps the order of the positions.
   *
   * Characterization: the same before and after #73136.
   */
  public function testRemoveWithoutWeightChange(): void {
    $form = $this->openModal(['A', 'B', 'C']);
    $values = $this->modalValues($form, ['A' => 1, 'B' => 2, 'C' => 3]);
    $form = $this->clickButton($values, 'remove_component_1', 'Remove');
    $this->assertSame([['A', 1], ['C', 2]], $this->components($form));
    $this->assertSame('Section', $form['components']['extra_field']['title']['#value']);
  }

  /**
   * Weights changed, then "Remove": the order chosen is kept.
   */
  public function testRemoveKeepsOrderChosenByWeights(): void {
    $form = $this->openModal(['A', 'B', 'C']);
    // Order chosen: B, C, A.
    $values = $this->modalValues($form, ['A' => 3, 'B' => 1, 'C' => 2]);
    $form = $this->clickButton($values, 'remove_component_1', 'Remove');
    // B removed: C, then A.
    $this->assertSame([['A', 2], ['C', 1]], $this->components($form));
    $this->assertSame('Section', $form['components']['extra_field']['title']['#value']);

    // Order chosen: C, B, A; the first one removed.
    $form = $this->openModal(['A', 'B', 'C']);
    $values = $this->modalValues($form, ['A' => 9, 'B' => 5, 'C' => 5]);
    $form = $this->clickButton($values, 'remove_component_0', 'Remove');
    // Equal weights: the order of the positions.
    $this->assertSame([['B', 1], ['C', 2]], $this->components($form));
  }

  /**
   * Weights changed, then "Add one more": the order chosen is kept.
   */
  public function testAddOneMoreKeepsOrderChosenByWeights(): void {
    $form = $this->openModal(['A', 'B', 'C']);
    $values = $this->modalValues($form, ['A' => 3, 'B' => 1, 'C' => 2]);
    $form = $this->clickButton($values, 'modal_widget_form_add_more', 'Add one more');
    $this->assertSame([['A', 3], ['B', 1], ['C', 2], ['', 4]], $this->components($form));
  }

  /**
   * Opens the modal on stored components, as the "Edit template" link does.
   *
   * @param string[] $titles
   *   Titles of the stored components, of weights 1, 2 and 3.
   *
   * @return array
   *   The form of the modal.
   */
  private function openModal(array $titles): array {
    $data = ['extra_field' => ['title' => 'Section']];
    foreach ($titles as $i => $title) {
      $data[] = ['_weight' => $i + 1, 'title' => $title];
    }
    $request = $this->modalRequest([], ['dialogOptions' => ['data' => json_encode($data)]]);
    $this->container->get('request_stack')->push($request);
    $form_state = new FormState();
    return $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
  }

  /**
   * Values the browser sends: titles kept, weights typed in the modal.
   *
   * @param array $form
   *   The form of the modal.
   * @param int[] $weights
   *   Weights typed, keyed by title.
   */
  private function modalValues(array $form, array $weights): array {
    $values = [
      'form_id' => $form['#form_id'],
      'form_build_id' => $form['#build_id'],
      'components' => ['extra_field' => ['title' => $form['components']['extra_field']['title']['#value']]],
      // The data of the field, in a hidden input of the modal.
      'dialogOptions' => ['data' => $form['dialogOptions']['data']['#value']],
    ];
    foreach ($this->components($form) as $i => [$title]) {
      $values['components'][$i] = ['title' => $title, '_weight' => (string) $weights[$title]];
    }
    return $values;
  }

  /**
   * Sends the AJAX submit of a button and builds the AJAX response.
   *
   * @return array
   *   The rebuilt form of the modal.
   */
  private function clickButton(array $values, string $name, string $label): array {
    $values += [
      '_triggering_element_name' => $name,
      '_triggering_element_value' => $label,
      '_drupal_ajax' => '1',
    ];
    $request = $this->modalRequest(['ajax_form' => 1, '_wrapper_format' => 'drupal_ajax'], $values);
    $this->container->get('request_stack')->push($request);
    $form_state = new FormState();
    try {
      $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
      $this->fail('The AJAX submit is handled by the AJAX response builder.');
    }
    catch (FormAjaxException $e) {
      $form = $e->getForm();
      $form_state = $e->getFormState();
    }
    $this->assertSame($name, $form_state->getTriggeringElement()['#name']);
    $this->assertFalse($form_state->hasAnyErrors());
    // The callback of the button, as FormAjaxSubscriber calls it.
    $response = $this->container->get('form_ajax_response_builder')->buildResponse($request, $form, $form_state, []);
    $this->assertInstanceOf(AjaxResponse::class, $response);
    return $form;
  }

  /**
   * A request to the modal form of the field.
   */
  private function modalRequest(array $query, array $post): Request {
    $query += [
      'field_id' => 'field_df',
      'widget_id' => self::WIDGET,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/vactory_dynamic_field/modal?' . http_build_query($query), 'POST', $post);
    $request->setSession(new Session(new MockArraySessionStorage()));
    return $request;
  }

  /**
   * Title and weight of each component of the form, by position.
   */
  private function components(array $form): array {
    $components = [];
    foreach ($form['components'] as $key => $element) {
      if (is_int($key)) {
        $components[] = [(string) $element['title']['#value'], (int) $element['_weight']['#value']];
      }
    }
    return $components;
  }

}
