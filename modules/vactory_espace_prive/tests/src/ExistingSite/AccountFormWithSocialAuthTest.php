<?php

namespace Drupal\Tests\vactory_espace_prive\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\UserInterface;

/**
 * Account pages of the private space, with social_auth enabled.
 *
 * These routes render the account form of the current user without a {user}
 * route parameter. social_auth 4.x alters that form and reads the parameter
 * without a guard: every signed-in user got a 500. Redmine #72287.
 *
 * @group vactory_espace_prive
 */
class AccountFormWithSocialAuthTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_espace_prive', 'social_auth'];

  /**
   * A signed-in user opens the profile page and gets the account form.
   */
  public function testProfilePageForAuthenticatedUser(): void {
    $this->assertAccountForm($this->createUser(), '/fr/espace-prive/profile');
  }

  /**
   * An administrator opens the profile page and gets the account form.
   */
  public function testProfilePageForAdministrator(): void {
    $this->assertAccountForm($this->createUser([], NULL, TRUE), '/fr/espace-prive/profile');
  }

  /**
   * A signed-in user opens the password page and gets the account form.
   */
  public function testEditPasswordPage(): void {
    $this->assertAccountForm($this->createUser(), '/fr/espace-prive/edit-password');
  }

  /**
   * Signs in, opens the page, checks the status and the form.
   *
   * @param \Drupal\user\UserInterface $account
   *   The user who signs in.
   * @param string $path
   *   The page, with its language prefix.
   */
  private function assertAccountForm(UserInterface $account, string $path): void {
    $this->drupalLogin($account);
    $this->drupalGet($this->baseUrl . $path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'form[id^="user-form"]');
    $this->assertSession()->fieldExists('pass[pass1]');
  }

}
