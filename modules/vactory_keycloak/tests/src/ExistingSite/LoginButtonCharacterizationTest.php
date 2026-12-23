<?php

namespace Drupal\Tests\vactory_keycloak\ExistingSite;

use Drupal\Core\Url;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Characterization of the Keycloak button of the Social Auth login block.
 *
 * Renders the block with the site's default theme, whose login-with template
 * may be overridden (Redmine #72180, before social_auth 4).
 *
 * @group vactory_keycloak
 * @group vactory_auth_characterization
 */
class LoginButtonCharacterizationTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_keycloak'];

  /**
   * The block links to the Keycloak login and names the network.
   */
  public function testKeycloakButton(): void {
    $block = \Drupal::service('plugin.manager.block')->createInstance('social_auth_login', []);
    $build = $block->build();
    $html = (string) \Drupal::service('renderer')->renderInIsolation($build);

    $this->assertStringContainsString(Url::fromRoute('vactory_keycloak.redirect_to_kc')->toString(), $html);
    $this->assertStringContainsString('Keycloak', $html);
  }

}
