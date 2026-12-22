<?php

namespace Drupal\Tests\vactory_academy\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\user\Entity\User;

/**
 * Rendering a course, with or without its instructor.
 *
 * The node preprocess hooks read the instructor of the course
 * (field_vactory_instructor). The field is required in the form only: a
 * course saved by code without it stopped the rendering, and every page that
 * listed it (the smart search) answered 500 (Redmine #72857).
 *
 * @group vactory_academy
 */
class AcademyNodeRenderTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * {@inheritdoc}
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads
   * rendered HTML, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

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
    // The lazy_image formatter of vactory_core, used by the displays of the
    // module, loads responsive image styles; the profile installs the module.
    $this->installWithDependencies(['responsive_image', 'node']);
    // The view of the module lists in the card view mode, installed by the
    // profile.
    $this->installProfileConfig(['core.entity_view_mode.node.card']);
    // The names of the instructor are fields of vactory_user, installed by the
    // profile.
    $this->installWithDependencies(['vactory_user', 'vactory_academy']);
    $this->container->get('theme_installer')->install(['stark']);
    $this->config('system.theme')->set('default', 'stark')->save();
  }

  /**
   * View modes of the course, with and without instructor.
   */
  public static function providerInstructor(): array {
    $cases = [];
    foreach (['smart_search', 'card', 'card_inline', 'full'] as $viewMode) {
      $cases["$viewMode, without instructor"] = [$viewMode, FALSE];
      $cases["$viewMode, with instructor"] = [$viewMode, TRUE];
    }
    return $cases;
  }

  /**
   * The course renders; the cards name its instructor.
   *
   * @dataProvider providerInstructor
   */
  public function testRender(string $viewMode, bool $withInstructor): void {
    $values = [
      'type' => 'vactory_academy',
      'title' => 'Academy course',
      'status' => 1,
    ];
    if ($withInstructor) {
      $instructor = User::create([
        'name' => 'instructor',
        'field_first_name' => 'ada',
        'field_last_name' => 'lovelace',
        'status' => 1,
      ]);
      $instructor->save();
      $values['field_vactory_instructor'] = $instructor->id();
    }
    $node = Node::create($values);
    $node->save();

    $build = $this->container->get('entity_type.manager')
      ->getViewBuilder('node')
      ->view($node, $viewMode);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('Academy course', $html);
    if (in_array($viewMode, ['card', 'card_inline'], TRUE)) {
      $this->assertSame($withInstructor, str_contains($html, 'Ada'));
    }
  }

}
