<?php

namespace Drupal\Tests\vactory_two_factors_auth\Kernel;

use Drupal\Core\Cache\CacheableResponse;
use Drupal\Core\PageCache\ResponsePolicyInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

/**
 * Login with the code (OTP): destination, settings access, page cache, schema.
 *
 * Until 3.4.1 (Redmine #71472): the page asked for before the login was lost
 * at the code step (the form then went to the profile); the settings route
 * required a permission that does not exist ("administer site
 * configurationt"); the code form could be served from the anonymous page
 * cache; concerned_roles had no schema.
 *
 * @group vactory_two_factors_auth
 */
#[RunTestsInSeparateProcesses]
class TwoFactorsAuthRoutesTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'vactory_two_factors_auth'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: its config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The shipped settings match their schema (strict schema check).
   */
  public function testShippedSettingsSchema(): void {
    $this->installConfig(['vactory_two_factors_auth']);
    $this->assertSame([], $this->config('vactory_two_factors_auth.settings')->get('concerned_roles'));
  }

  /**
   * The settings form is opened with "administer site configuration".
   */
  public function testSettingsRoutePermission(): void {
    $access = $this->container->get('access_manager');
    $this->assertTrue($access->checkNamedRoute('vactory_two_factors_auth.settings', [], $this->createUser(['administer site configuration'])));
    $this->assertFalse($access->checkNamedRoute('vactory_two_factors_auth.settings', [], $this->createUser(['access content'])));
  }

  /**
   * The code form is never stored in the anonymous page cache.
   */
  public function testOtpFormNotPageCached(): void {
    $route = $this->container->get('router.route_provider')->getRouteByName('vactory_two_factors_auth.otp_form');
    $request = Request::create('/espace-prive/verify-user/abc');
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'vactory_two_factors_auth.otp_form');
    $request->attributes->set(RouteObjectInterface::ROUTE_OBJECT, $route);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $this->container->get('request_stack')->push($request);
    $policy = $this->container->get('page_cache_response_policy');
    $this->assertSame(ResponsePolicyInterface::DENY, $policy->check(new CacheableResponse('form'), $request));
  }

  /**
   * Logs in from a login request; returns the code form address sent.
   */
  private function loginFrom(array $query): string {
    $request = Request::create('/user/login', 'POST', [], [], [], [], NULL);
    $request->query->replace($query);
    $request->setSession(new Session(new MockArraySessionStorage()));
    $request->attributes->set(RouteObjectInterface::ROUTE_NAME, 'user.login');
    $this->container->get('request_stack')->push($request);
    $this->container->get('current_route_match')->resetRouteMatch();

    // The hook sends its redirect itself: its body names the target.
    ob_start();
    vactory_two_factors_auth_user_login($this->createUser());
    $sent = ob_get_clean();
    $this->assertMatchesRegularExpression('#/espace-prive/verify-user/[0-9a-f]+#', $sent, 'The code form is sent.');
    preg_match('#url=\'([^\']+)\'#', $sent, $match);
    return html_entity_decode($match[1] ?? '');
  }

  /**
   * The local destination of the login is passed to the code form.
   */
  public function testDestinationKept(): void {
    $url = $this->loginFrom(['destination' => '/system/files/certificat.pdf?x=1']);
    parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
    $this->assertSame('/system/files/certificat.pdf?x=1', $query['destination'] ?? NULL, $url);
  }

  /**
   * An external destination is not passed on.
   */
  public function testExternalDestinationDropped(): void {
    foreach (['https://example.com/x', '//example.com/x'] as $destination) {
      $url = $this->loginFrom(['destination' => $destination]);
      $this->assertStringNotContainsString('destination', $url, $destination);
    }
  }

}
