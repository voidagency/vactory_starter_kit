<?php

namespace Drupal\Tests\vactory_mailchimp\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The subscription route of vactory_mailchimp, through the HTTP kernel.
 *
 * Requests go through routing and access checks, as a front would send them
 * (Redmine #71361).
 *
 * @group vactory_mailchimp
 */
class SubscribeRouteTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'mailchimp',
    'vactory_mailchimp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'mailchimp']);
    // Visitors read the site, as on every site of the fleet.
    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
  }

  /**
   * Handles a request the way the site does.
   */
  protected function handle(Request $request): Response {
    // An error page is built by a sub-request, which leaves a GET context on
    // the router: the next request of the same process would then get a 405.
    $this->container->get('router.no_access_checks')->setContext($this->container->get('router.request_context'));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * The subscription endpoint is gone: 404, for visitors and accounts.
   */
  public function testSubscriptionRouteRemoved(): void {
    $this->assertSame(404, $this->handle(Request::create('/_mailchimp', 'POST'))->getStatusCode());
    $this->assertSame(404, $this->handle(Request::create('/_mailchimp', 'POST', [
      'id' => 'list-1',
      'email' => 'someone@example.com',
    ]))->getStatusCode());

    $this->setCurrentUser($this->createUser(['access content']));
    $this->assertSame(404, $this->handle(Request::create('/_mailchimp', 'POST'))->getStatusCode());
  }

}
