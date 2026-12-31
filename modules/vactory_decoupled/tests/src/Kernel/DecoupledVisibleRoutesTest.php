<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Pages of the back office that stay visible on a decoupled site.
 *
 * On a decoupled site, hook_preprocess_html() replaces the page with a frame
 * of the front, except on the routes the back office must show itself. The
 * page that asks for the code of the second factor (tfa.entry) and the
 * confirmation of the logout were replaced: a person who set up the second
 * factor could not log in any more (Redmine #73580). The other pages of
 * the second factor were replaced too: its login form (tfa.login) and the
 * pages where a person sets it up, shown with the theme of the site to a
 * person who may not use the administration theme (Redmine #73631).
 *
 * The request is matched by the router (real routes of core and tfa), then
 * hook_preprocess_html() decides.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class DecoupledVisibleRoutesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path_alias',
    'key',
    'encrypt',
    'tfa',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('path_alias');
    // The module is not enabled (its dependencies are heavy): load its hooks.
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
    $this->setSetting('BASE_FRONTEND_URL', 'https://front.test/');
  }

  /**
   * The page that asks for the code of the second factor is not replaced.
   */
  public function testTfaEntryIsVisible(): void {
    $this->assertRouteIsVisible('/tfa/1/0123456789abcdef', 'tfa.entry');
  }

  /**
   * The login form of the second factor is not replaced.
   */
  public function testTfaLoginIsVisible(): void {
    $this->assertRouteIsVisible('/tfa/login', 'tfa.login');
  }

  /**
   * The pages where a person sets up the second factor are not replaced.
   */
  public function testTfaSetupPagesAreVisible(): void {
    $this->createUser();
    $this->assertRouteIsVisible('/user/1/security/tfa', 'tfa.overview');
    $this->assertRouteIsVisible('/user/1/security/tfa/tfa_totp', 'tfa.validation.setup');
    $this->assertRouteIsVisible('/user/1/security/tfa/tfa_totp/1', 'tfa.plugin.reset');
    $this->assertRouteIsVisible('/user/1/security/tfa/disable', 'tfa.disable');
  }

  /**
   * The pages of the second factor stay visible with a list of paths set.
   *
   * A site that set its own excluded paths (iframe_excluded_paths) needs no
   * line for the second factor.
   */
  public function testTfaPagesVisibleWithExcludedPathsSet(): void {
    // Written in the storage: the module, not enabled, has no schema here.
    $this->container->get('config.storage')->write('vactory_decoupled.settings', [
      'iframe_excluded_paths' => "/contact\n/newsletter",
    ]);
    $this->assertRouteIsVisible('/tfa/login', 'tfa.login');
    $this->assertRouteIsVisible('/tfa/1/0123456789abcdef', 'tfa.entry');
  }

  /**
   * The confirmation of the logout is not replaced.
   */
  public function testLogoutConfirmIsVisible(): void {
    $this->assertRouteIsVisible('/user/logout/confirm', 'user.logout.confirm');
  }

  /**
   * Unchanged: the login page is visible, another page shows the front.
   */
  public function testOtherRoutesUnchanged(): void {
    $this->assertRouteIsVisible('/user/login', 'user.login');
    $variables = $this->preprocess('/admin', 'system.admin');
    $this->assertTrue($variables['is_decoupled'] ?? FALSE);
    $this->assertSame('https://front.test/en/admin', $variables['iframe_url']);
  }

  /**
   * Asserts the page of a route is shown by the back office itself.
   *
   * @param string $path
   *   The path requested in the back office.
   * @param string $route_name
   *   The route the router must match.
   */
  protected function assertRouteIsVisible(string $path, string $route_name): void {
    $variables = $this->preprocess($path, $route_name);
    $this->assertArrayNotHasKey('is_decoupled', $variables, "$route_name is replaced by the front.");
    $this->assertArrayNotHasKey('iframe_url', $variables, "$route_name is replaced by the front.");
  }

  /**
   * Matches the path with the router and runs hook_preprocess_html().
   *
   * @param string $path
   *   The path requested in the back office.
   * @param string $route_name
   *   The route the router must match.
   *
   * @return array
   *   The variables of the html template.
   */
  protected function preprocess(string $path, string $route_name): array {
    $request = Request::create($path);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $attributes = $this->container->get('router.no_access_checks')->matchRequest($request);
    $this->assertSame($route_name, $attributes['_route']);
    $request->attributes->add($attributes);
    $this->container->get('request_stack')->push($request);
    $this->container->get('path.current')->setPath($path);
    $variables = [];
    vactory_decoupled_preprocess_html($variables);
    return $variables;
  }

}
