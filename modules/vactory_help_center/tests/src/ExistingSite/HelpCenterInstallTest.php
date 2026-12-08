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
   * The module and its content type are installed.
   */
  public function testInstalled(): void {
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('vactory_help_center'));
    $this->assertFalse(\Drupal::moduleHandler()->moduleExists('vactory_node_view_count'), 'Installed without vactory_node_view_count.');
    $type = \Drupal::entityTypeManager()->getStorage('node_type')->load('vactory_help_center');
    $this->assertNotNull($type);
  }

}
