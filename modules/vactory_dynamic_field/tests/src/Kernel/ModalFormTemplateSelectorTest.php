<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormAjaxException;
use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\node\Entity\NodeType;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Controller\ModalFormController;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The link "Choose template" opens the templates (Redmine #73156).
 *
 * With the setting "dropdown list of the templates"
 * (vactory_dynamic_field.settings:is_dropdown_select_templates), the modal
 * did not open: the tabs of the templates are not built in this mode, and
 * their sort failed (TypeError, ksort() on NULL). Goes through the route of
 * the modal (/admin/config/modal_form), with the query of the "Choose
 * template" link of the widget, then the AJAX submit of "Next".
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ModalFormTemplateSelectorTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The single widget of vactory_dynamic_field_preview_test.
   */
  const WIDGET = 'vactory_dynamic_field_preview_test:filled';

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
      'node',
      'vactory_dynamic_field',
      'vactory_dynamic_field_preview_test',
    ]);
    $this->installEntitySchema('node');
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'node',
      'type' => 'field_wysiwyg_dynamic',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_df',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
  }

  /**
   * Thumbnails (default): tabs of the templates, sorted.
   *
   * Characterization: the same before and after #73156.
   */
  public function testThumbnailsMode(): void {
    $form = $this->openModal();
    $this->assertSame('horizontal_tabs', $form['templates_tabs']['#type']);
    $this->assertArrayHasKey(self::WIDGET, $form['templates_tabs']['Content']['template']['#options']);
    $this->assertArrayNotHasKey('template', $form);
  }

  /**
   * Dropdown list: the modal opens on the list, "Next" opens the template.
   */
  public function testDropdownMode(): void {
    $this->config('vactory_dynamic_field.settings')->set('is_dropdown_select_templates', TRUE)->save();

    $form = $this->openModal();
    $this->assertSame('select', $form['template']['#type']);
    $this->assertArrayHasKey(self::WIDGET, $form['template']['#options']['Content']);
    $this->assertArrayNotHasKey('templates_tabs', $form);

    // "Next" with the template chosen in the list.
    $form = $this->clickNext($form, self::WIDGET);
    $this->assertSame('Title', (string) $form['components'][0]['title']['#title']);
  }

  /**
   * Opens the modal as the "Choose template" link does, by its route.
   *
   * @return array
   *   The form of the modal.
   */
  private function openModal(): array {
    $this->container->get('request_stack')->push($this->modalRequest([], []));
    $response = ModalFormController::create($this->container)->openModalForm();
    $commands = array_filter($response->getCommands(), fn ($command) => $command['command'] === 'openDialog');
    $this->assertCount(1, $commands);
    $this->assertNotEmpty(reset($commands)['data']);
    // The form the response holds.
    $form_state = new FormState();
    return $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
  }

  /**
   * Sends the AJAX submit of "Next" with a template.
   *
   * @return array
   *   The rebuilt form of the modal.
   */
  private function clickNext(array $form, string $template): array {
    $values = [
      'form_id' => $form['#form_id'],
      'form_build_id' => $form['#build_id'],
      'template' => $template,
      '_triggering_element_name' => 'op',
      '_triggering_element_value' => 'Next',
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
    $this->assertFalse($form_state->hasAnyErrors());
    $response = $this->container->get('form_ajax_response_builder')->buildResponse($request, $form, $form_state, []);
    $this->assertNotEmpty($response->getCommands());
    return $form;
  }

  /**
   * A request to the modal, with the query of the "Choose template" link.
   */
  private function modalRequest(array $query, array $post): Request {
    $query += [
      'field_name' => 'field_df',
      'field_bundle' => 'page',
      'entity_type_id' => 'node',
      'field_id' => 'field_df',
      'widget_id' => '',
      'wrapper_id' => 'field_df-dynamic-library-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/admin/config/modal_form?' . http_build_query($query), $post ? 'POST' : 'GET', $post);
    $request->setSession(new Session(new MockArraySessionStorage()));
    return $request;
  }

}
