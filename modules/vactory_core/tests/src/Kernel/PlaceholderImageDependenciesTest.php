<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The modules whose templates call vactory_placeholder_image() need it.
 *
 * The function is declared by vactory_core (Redmine #72981). A module whose
 * templates call it, enabled with its declared dependencies only (as by
 * "drush en"), must render them: without vactory_core among its dependencies,
 * Twig stops on an unknown function.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class PlaceholderImageDependenciesTest extends KernelTestBase {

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
  }

  /**
   * Modules, and one of their templates that calls the function.
   */
  public static function providerTemplates(): array {
    return [
      'widget preview' => [
        'vactory_dynamic_field_default',
        'modules/vactory_dynamic_field/modules/vactory_dynamic_field_default/widgets/10/static.html.twig',
      ],
      'footer' => [
        'vactory_footer',
        'modules/vactory_footer/templates/block--vactory-footer4.html.twig',
      ],
      'agency services' => [
        'vactory_appointment',
        'modules/vactory_appointment/templates/agency-services-listing.html.twig',
      ],
    ];
  }

  /**
   * The template renders with the declared dependencies of its module.
   *
   * @dataProvider providerTemplates
   */
  public function testTemplateRendersWithDeclaredDependencies(string $module, string $template): void {
    $this->enableWithDeclaredDependencies($module);
    // The footers load blocks (simplify_menu, block_content).
    if ($this->container->get('module_handler')->moduleExists('block_content')) {
      $this->installEntitySchema('block_content');
    }
    $source = file_get_contents(dirname(__DIR__, 5) . '/' . $template);
    $this->assertStringContainsString('vactory_placeholder_image(', $source);

    $build = ['#type' => 'inline_template', '#template' => $source, '#context' => []];
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);

    $this->assertStringContainsString('data:image/svg+xml,', $html);
  }

}
