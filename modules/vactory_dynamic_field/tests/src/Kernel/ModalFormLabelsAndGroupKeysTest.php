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
 * The modal opens templates without labels or with named groups (#73146).
 *
 * A field without "label" (a hidden field, radios, as in the templates
 * vactory_decoupled_espace_prive:signup and vactory_dynamic_field_nodes_last:0)
 * raised "Undefined array key" warnings. In a group of the components, the
 * key g_name was read as a field ("Cannot access offset of type string on
 * string": the modal did not open); in a group of the common fields, g_title
 * and g_name were built as fields without type. Opens the modal of a widget,
 * as the "Edit template" link does.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ModalFormLabelsAndGroupKeysTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * PHP warnings and deprecations raised by the modal form.
   *
   * @var string[]
   */
  protected array $modalErrors = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'vactory_dynamic_field',
      'vactory_dynamic_field_labels_test',
      'vactory_dynamic_field_last_nodes',
    ]);
  }

  /**
   * Fields without label, groups with g_title and g_name.
   */
  public function testTemplateWithoutLabelsAndNamedGroups(): void {
    $form = $this->openModal('vactory_dynamic_field_labels_test:without-labels');
    $this->assertSame([], $this->modalErrors);

    // Fields without label: no title.
    $this->assertSame('', (string) $form['components'][0]['choice']['#title']);
    $this->assertSame('', (string) $form['components'][0]['id']['#title']);
    $this->assertSame('', (string) $form['components']['extra_field']['intro']['#title']);
    $this->assertSame('', (string) $form['components'][0]['group_named']['subtitle']['#title']);
    $this->assertSame('components[0][choice]', $form['components'][0]['choice']['#name']);

    // Groups: their keys are not fields.
    $this->assertSame('named_group_0', $form['components'][0]['group_named']['#name']);
    $this->assertSame('Named group', (string) $form['components'][0]['group_named']['#title']);
    $this->assertSame(['title', 'subtitle'], $this->children($form['components'][0]['group_named']));
    $this->assertSame('extra_group', $form['components']['extra_field']['group_extra']['#name']);
    $this->assertSame(['title'], $this->children($form['components']['extra_field']['group_extra']));
    $this->assertSame('components[extra_field][group_extra][title]', $form['components']['extra_field']['group_extra']['title']['#name']);
  }

  /**
   * A template of the profile with a field without label.
   */
  public function testLastNodesTemplate(): void {
    $form = $this->openModal('vactory_dynamic_field_nodes_last:0');
    $this->assertSame([], $this->modalErrors);
    $this->assertSame('', (string) $form['components'][0]['content_type_or_entity_queue']['#title']);
    $this->assertSame('Titre', (string) $form['components'][0]['group_introduction']['title']['#title']);
  }

  /**
   * Opens the modal of a widget, collecting its PHP warnings.
   *
   * @return array
   *   The form of the modal.
   */
  private function openModal(string $widget): array {
    $query = [
      'field_id' => 'field_df',
      'widget_id' => $widget,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/admin/config/modal_form?' . http_build_query($query));
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);

    $previous = set_error_handler(function (int $level, string $message, string $file, int $line) use (&$previous) {
      if (str_ends_with($file, 'ModalForm.php')) {
        $this->modalErrors[] = "$message (line $line)";
        return TRUE;
      }
      return $previous ? $previous($level, $message, $file, $line) : FALSE;
    });
    $form_state = new FormState();
    try {
      return $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
    }
    finally {
      restore_error_handler();
    }
  }

  /**
   * The children of an element, without the properties.
   */
  private function children(array $element): array {
    return array_values(array_filter(array_keys($element), fn ($key) => is_string($key) && $key[0] !== '#' && !str_starts_with($key, 'dummy_')));
  }

}
