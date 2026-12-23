<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Element\DynamicViews;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * The popin of a template with a dynamic_views field.
 *
 * A template whose defaults declare neither args nor entity_queue, as the
 * examples shipped by the profile, raised three PHP warnings at each opening
 * of the popin, and a view that does not exist ended in a fatal error at the
 * validation, instead of the message of the field, and at the render
 * (Redmine #73181).
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class DynamicViewsModalTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The widget of vactory_dynamic_field_views_test.
   */
  const WIDGET = 'vactory_dynamic_field_views_test:list';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * PHP warnings and notices raised while the popin is built.
   */
  private array $warnings = [];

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
   * A new component: the defaults of the template, no warning.
   */
  public function testNewComponent(): void {
    $element = $this->openModal(NULL)['components'][0]['views'];
    $this->assertSame([], $this->warnings);
    $this->assertSame('content_recent', $element['views_id']['#default_value']);
    $this->assertSame('', $element['args']['#default_value']);
    $this->assertSame('', $element['entity_queue']['#default_value']);
    $this->assertSame([], $element['vocabularies']['#default_value']);
    $this->assertSame("id|id\ntitle|title", $element['fields']['#default_value']);
  }

  /**
   * A stored component: its values, no warning.
   */
  public function testStoredComponent(): void {
    $element = $this->openModal([
      [
        '_weight' => 1,
        'views' => [
          'views_id' => 'content_recent',
          'views_display_id' => 'block_1',
          'limit' => '2',
          'args' => ['a', 'b'],
          'fields' => ['id' => 'id'],
        ],
      ],
    ])['components'][0]['views'];
    $this->assertSame([], $this->warnings);
    $this->assertSame('2', $element['limit']['#default_value']);
    $this->assertSame('a,b', $element['args']['#default_value']);
    $this->assertSame('id|id', $element['fields']['#default_value']);
  }

  /**
   * A view that does not exist: the message of the field, no fatal error.
   */
  public function testUnknownView(): void {
    $form = $this->openModal(NULL);
    $element = $form['components'][0]['views'];
    $element['views_id']['#value'] = 'missing';
    $element['views_display_id']['#value'] = 'default';
    $element['entity_queue']['#value'] = '';
    $form_state = new FormState();
    DynamicViews::validateElement($element, $form_state, $form);
    $this->assertSame(['Views ID missing is not valid.'], array_map('strval', array_values($form_state->getErrors())));
  }

  /**
   * A stored view that no longer exists: an empty answer, no fatal error.
   */
  public function testRenderUnknownView(): void {
    $this->warnings = [];
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
      $this->warnings[] = $message . ' (' . basename($file) . ':' . $line . ')';
      return TRUE;
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    try {
      $result = $this->container->get('vactory.views.to_api')->normalize([
        'views_id' => 'missing',
        'views_display_id' => 'default',
      ]);
    }
    finally {
      restore_error_handler();
    }
    $this->assertSame([], $result);
    $this->assertSame([], $this->warnings);
  }

  /**
   * Opens the popin, as the "Edit template" link does.
   *
   * @param array|null $data
   *   The stored components, or NULL for a new one.
   *
   * @return array
   *   The form of the popin.
   */
  private function openModal(?array $data): array {
    $query = [
      'field_id' => 'field_df',
      'widget_id' => self::WIDGET,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $post = $data === NULL ? [] : ['dialogOptions' => ['data' => json_encode($data)]];
    $request = Request::create('/vactory_dynamic_field/modal?' . http_build_query($query), 'POST', $post);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $this->warnings = [];
    set_error_handler(function (int $level, string $message, string $file, int $line): bool {
      $this->warnings[] = $message . ' (' . basename($file) . ':' . $line . ')';
      return TRUE;
    }, E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE);
    $form_state = new FormState();
    try {
      return $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
    }
    finally {
      restore_error_handler();
    }
  }

}
