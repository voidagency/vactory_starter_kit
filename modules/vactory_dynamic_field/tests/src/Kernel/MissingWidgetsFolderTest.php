<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * A platform whose widgets folder is missing has no widget (Redmine #73020).
 *
 * The lists of widgets (the templates of the dashboard, the modal of the
 * Dynamic Field) answered 500: Symfony Finder throws on a missing folder.
 * The other platforms are listed as before.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class MissingWidgetsFolderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'vactory_dynamic_field',
    'vactory_dynamic_field_preview_test',
    'vactory_dynamic_field_missing_folder_test',
  ];

  /**
   * The lists skip the platform without folder, and keep the others.
   */
  public function testListsSkipMissingFolder(): void {
    /** @var \Drupal\vactory_dynamic_field\WidgetsManager $manager */
    $manager = $this->container->get('vactory_dynamic_field.vactory_provider_manager');

    // The service of /api/vactory-dashboard/templates and of the modal.
    $modal = $manager->getModalWidgetsList();
    $this->assertArrayHasKey('vactory_dynamic_field_preview_test:filled', $modal['Content']);

    $list = $manager->getWidgetsList();
    $this->assertSame([], $list['vactory_dynamic_field_missing_folder_test']);
    $this->assertArrayHasKey('vactory_dynamic_field_preview_test:filled', $list['vactory_dynamic_field_preview_test']);
  }

}
