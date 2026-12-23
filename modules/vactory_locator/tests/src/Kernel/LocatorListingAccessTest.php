<?php

namespace Drupal\Tests\vactory_locator\Kernel;

use Drupal\Core\Session\AccountInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Access to the JSON listings of the locator, on a new site.
 *
 * The locator blocks load their points from these listings in the browser of
 * the visitor. Until 3.4.1, the two listings inherited the access of the
 * default display of the view (administration roles): a visitor got 403 and
 * the map stayed empty (Redmine #73027).
 *
 * @group vactory_locator
 */
#[RunTestsInSeparateProcesses]
class LocatorListingAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * Dependencies of the module ship config without schema.
   *
   * For example vactory_google_places.settings. This test checks route
   * access, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Routes of the listings used by the locator blocks.
   */
  private const LISTINGS = [
    'view.vactory_locator.vactory_locator_listing',
    'view.vactory_locator.vactory_locator_listing_agence',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules live in the profile: their config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    // The view also depends on a role and a module that the profile provides
    // on a site, not the dependencies of vactory_locator: without them, its
    // optional config is not installed.
    Role::create(['id' => 'super_administrator', 'label' => 'Super administrator'])->save();
    // As on a site: the module, its dependencies and its optional config.
    $this->container->get('module_installer')->install(['better_exposed_filters', 'vactory_locator']);
    $this->container = \Drupal::getContainer();
    User::create(['uid' => 0, 'name' => ''])->save();
  }

  /**
   * Whether an account may open the route of a listing.
   */
  private function canOpen(string $route, AccountInterface $account): bool {
    $this->assertNotNull(View::load('vactory_locator'), 'The view of the locator is installed.');
    return $this->container->get('access_manager')->checkNamedRoute($route, ['arg_0' => 'all'], $account);
  }

  /**
   * A visitor with "access content" opens both listings.
   */
  public function testVisitorOpensListings(): void {
    Role::load(AccountInterface::ANONYMOUS_ROLE)->grantPermission('access content')->save();
    $anonymous = User::getAnonymousUser();
    foreach (self::LISTINGS as $route) {
      $this->assertTrue($this->canOpen($route, $anonymous), $route);
    }
  }

  /**
   * Without "access content", the listings stay closed.
   */
  public function testAccessContentRequired(): void {
    Role::load(AccountInterface::ANONYMOUS_ROLE)->revokePermission('access content')->save();
    $anonymous = User::getAnonymousUser();
    foreach (self::LISTINGS as $route) {
      $this->assertFalse($this->canOpen($route, $anonymous), $route);
    }
  }

  /**
   * The administration listing keeps the access of the default display.
   */
  public function testAdminListingUnchanged(): void {
    $account = $this->createUser(['access content']);
    $this->assertFalse($this->canOpen('view.vactory_locator.admin_entities_listing', $account));
  }

}
