<?php

namespace Drupal\Tests\vactory_espace_prive\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Entity access on the private space profile pages, over real HTTP.
 *
 * The profile edit and user view pages of the private space used to check
 * only the 'administer users' permission, ignoring the access control of the
 * user entity: the routes carry '_access: TRUE' or a plain permission, so no
 * hook_user_access() of a project was applied either (Redmine #73605).
 *
 * @group vactory_espace_prive
 */
class ProfileEntityAccessTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_espace_prive'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    // The debug HTML output of the browser tests goes to a fixed directory
    // under the Drupal root, read-only here; it is debug output, the test
    // does not need it (the run reported it as risky output otherwise).
    putenv('BROWSERTEST_OUTPUT_FILE');
    parent::setUp();
  }

  /**
   * The owner keeps access to its own profile pages.
   */
  public function testOwnerKeepsAccessToOwnProfile(): void {
    $account = $this->createUser();
    $this->drupalLogin($account);
    $this->assertAccountForm('/fr/espace-prive/profile/' . $account->id());
    $this->drupalGet($this->baseUrl . '/fr/espace-prive/welcome/' . $account->id());
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * A user without rights on another account gets 403 on its pages.
   */
  public function testUserWithoutRightsOnOtherAccountGets403(): void {
    $viewer = $this->createUser();
    $other = $this->createUser();
    $this->drupalLogin($viewer);
    $this->drupalGet($this->baseUrl . '/fr/espace-prive/profile/' . $other->id());
    $this->assertSession()->statusCodeEquals(403);
    $this->drupalGet($this->baseUrl . '/fr/espace-prive/welcome/' . $other->id());
    $this->assertSession()->statusCodeEquals(403);
  }

  /**
   * An administrator still manages the other accounts.
   */
  public function testAdministratorStillManagesOtherAccounts(): void {
    $admin = $this->createUser([], NULL, TRUE);
    $other = $this->createUser();
    $this->drupalLogin($admin);
    $this->assertAccountForm('/fr/espace-prive/profile/' . $other->id());
    $this->drupalGet($this->baseUrl . '/fr/espace-prive/welcome/' . $other->id());
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * Opens the page, checks the status and the account form.
   *
   * The page may redirect (own profile goes to the cleaned profile route):
   * the redirect is followed.
   *
   * @param string $path
   *   The page, with its language prefix.
   */
  private function assertAccountForm(string $path): void {
    $this->drupalGet($this->baseUrl . $path);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', 'form[id^="user-form"]');
  }

}
