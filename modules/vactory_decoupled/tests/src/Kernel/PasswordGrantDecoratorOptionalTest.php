<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * Module vactory_decoupled without simple_oauth_password_grant (#73600).
 *
 * The user repository of the password grant is decorated by
 * vactory_decoupled. When simple_oauth_password_grant is not enabled (a site
 * where it is only installed by an update), the container must still be
 * built: the decorator is left out, there is no password grant to guard. The
 * login route of the front answers with an OAuth error, not a 500.
 *
 * Same modules as PathTranslatorViewAccessTest, which enables
 * vactory_decoupled with simple_oauth but without the password grant.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class PasswordGrantDecoratorOptionalTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'file',
    'image',
    'options',
    'datetime',
    'link',
    'path',
    'path_alias',
    'redirect',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'contact',
    'consumers',
    'simple_oauth',
    'metatag',
    'simplify_menu',
    'token',
    'twig_tweak',
    'block',
    'block_content',
    'vactory_core',
    'vactory_dynamic_field',
    'vactory_decoupled',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('consumer');
    $this->installEntitySchema('path_alias');
    $this->installConfig(['system', 'user']);
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * The container is built and the login route answers an OAuth error.
   */
  public function testLoginRouteWithoutPasswordGrant(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('simple_oauth_password_grant'));
    $this->assertFalse($this->container->has('simple_oauth_password_grant.repositories.user'));
    $this->assertFalse($this->container->has('vactory_decoupled.password_grant_user_repository'));
    $this->assertTrue($this->container->has('vactory_decoupled.password_login_policy'));

    $response = $this->container->get('http_kernel')->handle(Request::create('/oauth/login-token', 'POST', [
      'grant_type' => 'password',
      'client_id' => 'no-such-client',
      'client_secret' => 'secret',
      'username' => 'no-such-account',
      'password' => 'password',
    ]));
    $this->assertContains($response->getStatusCode(), [400, 401], (string) $response->getContent());
    $this->assertArrayHasKey('error', json_decode((string) $response->getContent(), TRUE) ?? []);
  }

}
