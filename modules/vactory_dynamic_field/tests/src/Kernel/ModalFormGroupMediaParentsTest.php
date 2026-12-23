<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Form\ModalForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * A media in a group keeps the names of the other fields (Redmine #73155).
 *
 * The media library element of an image, a file or a remote video is built
 * under parents of its own (the #parents of the form, changed for it). After
 * a file or a remote video in a group of the components, the parents were
 * not put back: the fields built after it were named under the media
 * (components[0][group_media][media][components][0][after]), and their
 * values were not saved at their place. Opens the modal of a widget, as the
 * "Edit template" link does.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ModalFormGroupMediaParentsTest extends KernelTestBase {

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
      'vactory_dynamic_field_group_media_test',
    ]);
  }

  /**
   * Widgets with a media of each type in a group.
   *
   * The image is the characterization: the same before and after #73155.
   */
  public static function widgets(): array {
    return [
      'image' => ['group-image'],
      'file' => ['group-file'],
      'remote video' => ['group-remote-video'],
    ];
  }

  /**
   * The fields after the media keep their names, the media its parents.
   */
  #[DataProvider('widgets')]
  public function testFieldsAfterTheMediaKeepTheirNames(string $widget): void {
    $form = $this->openModal($widget);

    $this->assertSame('components[extra_field][title]', $form['components']['extra_field']['title']['#name']);
    $this->assertSame('components[0][before]', $form['components'][0]['before']['#name']);
    $this->assertSame('components[0][group_media][caption]', $form['components'][0]['group_media']['caption']['#name']);
    $this->assertSame('components[0][after]', $form['components'][0]['after']['#name']);
    // The media, under the parents built for it.
    $this->assertSame(['components', 0, 'group_media', 'media'], array_slice($form['components'][0]['group_media']['media']['#parents'], 0, 4));
    $this->assertSame(['components', 'extra_field', 'group_extra', 'media'], array_slice($form['components']['extra_field']['group_extra']['media']['#parents'], 0, 4));
    // The form itself.
    $this->assertSame([], $form['#parents']);
  }

  /**
   * Opens the modal of a widget, with stored data.
   *
   * @return array
   *   The form of the modal.
   */
  private function openModal(string $widget): array {
    $data = [
      'extra_field' => ['title' => 'Section'],
      ['_weight' => 1, 'before' => 'B', 'group_media' => ['caption' => 'C'], 'after' => 'A'],
    ];
    $query = [
      'field_id' => 'field_df',
      'widget_id' => 'vactory_dynamic_field_group_media_test:' . $widget,
      'wrapper_id' => 'df-test-wrapper',
      'cardinality' => 1,
    ];
    $request = Request::create('/admin/config/modal_form?' . http_build_query($query), 'POST', ['dialogOptions' => ['data' => json_encode($data)]]);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $form_state = new FormState();
    return $this->container->get('form_builder')->buildForm(ModalForm::class, $form_state);
  }

}
