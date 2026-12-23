<?php

namespace Drupal\Tests\vactory_help_center\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Vactory_help_center installs on a site of the profile.
 *
 * Its content type shipped a third-party setting of vactory_node_view_count,
 * a module it does not declare: "drush en vactory_help_center" failed with
 * UnmetDependenciesException on a site without that module (Redmine #72210).
 *
 * @group vactory_help_center
 */
class HelpCenterInstallTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_help_center'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The test proves the install without vactory_node_view_count: on a site
    // where that module is on, it proves nothing (Redmine #72210).
    if (\Drupal::moduleHandler()->moduleExists('vactory_node_view_count')) {
      $this->markTestSkipped('vactory_node_view_count is installed on the test site: the install without it cannot be checked.');
    }
  }

  /**
   * The module and its content type are installed.
   */
  public function testInstalled(): void {
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('vactory_help_center'));
    $type = \Drupal::entityTypeManager()->getStorage('node_type')->load('vactory_help_center');
    $this->assertNotNull($type);
  }

}
