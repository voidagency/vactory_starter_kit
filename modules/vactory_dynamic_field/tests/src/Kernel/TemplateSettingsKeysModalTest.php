<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Keys of template fields, as the modal of the field reads them.
 *
 * Misspelled keys in the settings.yml of templates were ignored without an
 * error (Redmine #72854): "lable" left a field without its label, and
 * "required" inside "options" (not a property of a form element) made the
 * modal of the template fail. The modal is opened as the "Choose template"
 * link does.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class TemplateSettingsKeysModalTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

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
      'vactory_dynamic_field_default',
      'vactory_user_guide',
    ]);
  }

  /**
   * The extra field "intro" of a template has its label.
   */
  public function testExtraFieldHasItsLabel(): void {
    $form = $this->openModal('vactory_default:14');
    $this->assertSame('Introduction', (string) $form['components']['extra_field']['intro']['#title']);
  }

  /**
   * The popover template of vactory_user_guide opens, its fields required.
   */
  public function testPopoverTemplateOpens(): void {
    $form = $this->openModal('vactory_user_guide_tours:popover');
    $this->assertTrue($form['components'][0]['selector']['#required']);
    $this->assertTrue($form['components'][0]['content']['#required']);
    $delay = $form['components']['extra_field']['group_tours_options']['delay'];
    $this->assertSame('set to 0 to show the popover once the page is ready', (string) $delay['#description']);
  }

  /**
   * Opens the modal of a template, without stored data.
   */
  private function openModal(string $widget): array {
    $query = [
      'field_id' => 'field_df',
      'widget_id' => $widget,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/vactory_dynamic_field/modal?' . http_build_query($query), 'POST', ['dialogOptions' => ['data' => '']]);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $form = $this->container->get('form_builder')->buildForm(ModalForm::class, new FormState());
    // Rendered as the modal is: every element must be a valid render array.
    $this->container->get('renderer')->renderInIsolation($form);
    return $form;
  }

}
