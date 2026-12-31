<?php

namespace Drupal\Tests\vactory_espace_prive\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_espace_prive\Controller\EspacePriveController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * The profile pages of the private space follow the user entity access.
 *
 * The controller used to check only the 'administer users' permission: a
 * hook_user_access() of a project denying an account was ignored (Redmine
 * #73605). The hook is implemented by the test module
 * vactory_espace_prive_access_test, driven by state.
 *
 * @group vactory_espace_prive
 */
#[RunTestsInSeparateProcesses]
class ProfileEntityAccessTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'datetime',
    'taxonomy',
    'node',
    'vactory_espace_prive',
    'vactory_espace_prive_access_test',
  ];

  /**
   * Config of the module without schema in the test environment.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = [
    'vactory_espace_prive.settings',
    'ultimate_cron.job.vactory_espace_prive_cron',
    'language.content_settings.taxonomy_term.users_groups',
  ];

  /**
   * The state key holding the denials of the test hook.
   */
  private const DENY_STATE_KEY = 'vactory_espace_prive_access_test.deny';

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::state()->delete(self::DENY_STATE_KEY);
    parent::tearDown();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['vactory_espace_prive']);
  }

  /**
   * A hook_user_access() of a project denies the profile edit of an account.
   */
  public function testHookUserAccessDeniesProfileEdit(): void {
    $admin = $this->createUser(['administer users']);
    $other = $this->createUser();
    \Drupal::state()->set(self::DENY_STATE_KEY, [$other->id() => ['update']]);
    \Drupal::currentUser()->setAccount($admin);
    $controller = EspacePriveController::create($this->container);
    $this->expectException(AccessDeniedHttpException::class);
    $controller->profile($other);
  }

  /**
   * A hook_user_access() of a project denies the view of an account.
   */
  public function testHookUserAccessDeniesUserView(): void {
    $admin = $this->createUser(['administer users']);
    $other = $this->createUser();
    \Drupal::state()->set(self::DENY_STATE_KEY, [$other->id() => ['view']]);
    \Drupal::currentUser()->setAccount($admin);
    $controller = EspacePriveController::create($this->container);
    $this->expectException(AccessDeniedHttpException::class);
    $controller->userView($other);
  }

  /**
   * Without a denial, an administrator still sees the other account.
   */
  public function testAdministratorStillViewsOtherAccount(): void {
    $admin = $this->createUser(['administer users']);
    $other = $this->createUser();
    \Drupal::currentUser()->setAccount($admin);
    $controller = EspacePriveController::create($this->container);
    $build = $controller->userView($other);
    $this->assertSame('user', $build['#theme']);
    $this->assertSame($other->id(), $build['#user']->id());
  }

  /**
   * The owner is sent to its own profile pages, without hook denial.
   */
  public function testOwnerIsRedirectedToItsOwnPages(): void {
    $account = $this->createUser();
    \Drupal::currentUser()->setAccount($account);
    $controller = EspacePriveController::create($this->container);
    $response = $controller->profile($account);
    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertStringContainsString('/espace-prive/profile', $response->getTargetUrl());
    $response = $controller->userView($account);
    $this->assertInstanceOf(RedirectResponse::class, $response);
    $this->assertStringContainsString('/espace-prive/welcome', $response->getTargetUrl());
  }

  /**
   * A hook_user_access() of a project does not touch the owner's own pages.
   */
  public function testHookUserAccessDoesNotTouchOwnPages(): void {
    $account = $this->createUser();
    \Drupal::state()->set(self::DENY_STATE_KEY, [$account->id() => ['view', 'update']]);
    \Drupal::currentUser()->setAccount($account);
    $controller = EspacePriveController::create($this->container);
    $this->assertInstanceOf(RedirectResponse::class, $controller->profile($account));
    $this->assertInstanceOf(RedirectResponse::class, $controller->userView($account));
  }

}
