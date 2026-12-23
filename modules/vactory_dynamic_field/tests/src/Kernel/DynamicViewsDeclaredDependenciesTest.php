<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Element\DynamicViews;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The dynamic_views field with the dependencies vactory_dynamic_field declares.
 *
 * The element and its rendering (ViewsToApi) use views and taxonomy, and the
 * entity queues of entityqueue, without declaring them: on a site where
 * "drush en vactory_dynamic_field" did not bring them, the popin and the
 * render ended in a fatal error (Redmine #73183). views and taxonomy are
 * declared; entityqueue stays optional (not enabled on every site): its
 * field is offered only when the module is enabled.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DynamicViewsDeclaredDependenciesTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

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
    // Node gives the view content_recent; entityqueue is not enabled.
    $this->installWithDependencies([
      'node',
      'vactory_dynamic_field',
      'vactory_dynamic_field_views_test',
    ]);
    $this->setUpCurrentUser([], ['access content']);
  }

  /**
   * Views and taxonomy come with the module.
   */
  public function testDependenciesEnabled(): void {
    $module_handler = $this->container->get('module_handler');
    $this->assertTrue($module_handler->moduleExists('views'));
    $this->assertTrue($module_handler->moduleExists('taxonomy'));
    $this->assertFalse($module_handler->moduleExists('entityqueue'));
  }

  /**
   * The popin opens; without entityqueue, no entity queue field.
   */
  public function testModalWithoutEntityqueue(): void {
    $element = $this->openModal()['components'][0]['views'];
    $this->assertSame('content_recent', $element['views_id']['#default_value']);
    $this->assertFalse($element['entity_queue']['#access']);
    // The empty option only.
    $this->assertSame([''], array_keys($element['entity_queue']['#options']));
  }

  /**
   * A stored entity queue, without entityqueue: validated, no fatal error.
   */
  public function testValidateStoredQueueWithoutEntityqueue(): void {
    $form = $this->openModal();
    $element = $form['components'][0]['views'];
    $element['views_id']['#value'] = 'content_recent';
    $element['views_display_id']['#value'] = 'block_1';
    $element['entity_queue']['#value'] = 'a_queue';
    $form_state = new FormState();
    DynamicViews::validateElement($element, $form_state, $form);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * The view is rendered for the front, with its exposed vocabularies.
   */
  public function testRender(): void {
    $result = $this->container->get('vactory.views.to_api')->normalize([
      'views_id' => 'content_recent',
      'views_display_id' => 'block_1',
      'fields' => ['id' => 'id'],
      'vocabularies' => [],
    ]);
    $this->assertSame([], $result['nodes']);
    $this->assertSame([], $result['exposed']);
  }

  /**
   * Opens the popin of a new component, as the "Edit template" link does.
   */
  private function openModal(): array {
    $query = [
      'field_id' => 'field_df',
      'widget_id' => 'vactory_dynamic_field_views_test:list',
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/vactory_dynamic_field/modal?' . http_build_query($query), 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    return $this->container->get('form_builder')->buildForm(ModalForm::class, new FormState());
  }

}
