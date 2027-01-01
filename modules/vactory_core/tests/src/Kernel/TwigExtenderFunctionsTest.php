<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The Twig functions of twig_extender are provided by vactory_core.
 *
 * The profile removed drupal/twig_extender from its composer in 2022 (Redmine
 * #31099). Its Twig plugins VactoryImage and VactoryImageURL are replaced by
 * the functions vactory_image and get_image_url of vactory_core's
 * TwigExtension, so the templates of the projects keep rendering (Redmine
 * #72412).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class TwigExtenderFunctionsTest extends KernelTestBase {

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
    $this->enableWithDeclaredDependencies('vactory_core');
    // get_image_url() loads a media entity: the entity type must exist.
    $this->installConfig(['language']);
    $this->container->get('module_installer')->install(['media']);
    $this->container = \Drupal::getContainer();
    $this->installEntitySchema('media');
  }

  /**
   * The functions replacing the twig_extender plugins are registered in Twig.
   */
  public function testTwigExtenderFunctionsAreProvided(): void {
    $names = array_map(static fn ($function) => $function->getName(), $this->container->get('twig')->getFunctions());
    $this->assertContains('vactory_image', $names);
    $this->assertContains('get_image_url', $names);
    $this->assertContains('get_image', $names);
  }

  /**
   * A template calling the functions renders without an unknown function.
   */
  public function testTemplateCallingTheFunctionsRenders(): void {
    $build = [
      '#type' => 'inline_template',
      '#template' => '{{ vactory_image(0) }}|{{ get_image_url(0) }}|{{ get_image(0) }}',
    ];
    $this->assertSame('||', (string) $this->container->get('renderer')->renderInIsolation($build));
  }

}
