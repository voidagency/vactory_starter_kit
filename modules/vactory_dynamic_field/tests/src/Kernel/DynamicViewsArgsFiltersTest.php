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
 * The popin of a template whose dynamic_views field declares args_filters.
 *
 * The options of the template are merged into the element: the key
 * args_filters (without "#") stayed in the element, the form builder took it
 * for a child element and the popin ended in a 500, InvalidArgumentException
 * "type" is an invalid render array key (Redmine #73227).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DynamicViewsArgsFiltersTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The widget of vactory_dynamic_field_views_test with args_filters.
   */
  const WIDGET = 'vactory_dynamic_field_views_test:filters';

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
    // The modules the element uses, installed on the sites of the profile.
    $this->installWithDependencies([
      'views',
      'taxonomy',
      'entityqueue',
      'vactory_dynamic_field',
      'vactory_dynamic_field_views_test',
    ]);
  }

  /**
   * Opens the popin, as the "Edit template" link does.
   *
   * @return array
   *   The form of the popin.
   */
  private function openModal(): array {
    $query = [
      'field_id' => 'field_df',
      'widget_id' => self::WIDGET,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/vactory_dynamic_field/modal?' . http_build_query($query), 'POST');
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $form_state = new FormState();
    return $this->container->get('form_builder')
      ->buildForm(ModalForm::class, $form_state);
  }

  /**
   * The popin opens: the definition is not left in the element.
   */
  public function testModalOpens(): void {
    $element = $this->openModal()['components'][0]['views'];
    $this->assertArrayNotHasKey('args_filters', $element);
  }

  /**
   * The filters of the template are in the form, as the definition says.
   */
  public function testFiltersBuilt(): void {
    $element = $this->openModal()['components'][0]['views'];
    $this->assertSame('details', $element['filters']['#type']);
    $this->assertSame('entity_autocomplete', $element['filters']['tags']['#type']);
    $this->assertSame('taxonomy_term', $element['filters']['tags']['#target_type']);
    $this->assertSame(['tags'], $element['filters']['tags']['#selection_settings']['target_bundles']);
  }

}
