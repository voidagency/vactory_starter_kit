<?php

namespace Drupal\Tests\vactory_user\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_user\VactoryUserServiceProvider;
use Symfony\Component\DependencyInjection\Definition;

/**
 * Persistent login is turned off on a site with tfa (Redmine #73579).
 *
 * The token handler of persistent_login opens a session from its cookie: as
 * an authentication provider in persistent_login 2.x, on the request event in
 * 1.x. With tfa enabled, both tags are removed, so the cookie opens nothing.
 *
 * @coversDefaultClass \Drupal\vactory_user\VactoryUserServiceProvider
 * @group vactory_user
 */
class VactoryUserServiceProviderTest extends UnitTestCase {

  /**
   * With tfa, the token handler opens no session and sets no cookie.
   *
   * @covers ::alter
   */
  public function testTfaRemovesTokenHandlerTags(): void {
    $container = $this->container(['tfa', 'persistent_login']);
    (new VactoryUserServiceProvider())->alter($container);

    $definition = $container->getDefinition('persistent_login.token_handler');
    $this->assertFalse($definition->hasTag('authentication_provider'));
    $this->assertFalse($definition->hasTag('event_subscriber'));
    $this->assertTrue($container->getParameter(VactoryUserServiceProvider::PERSISTENT_LOGIN_DISABLED));
  }

  /**
   * Without tfa, persistent login works as before.
   *
   * @covers ::alter
   */
  public function testWithoutTfaKeepsTokenHandler(): void {
    $container = $this->container(['persistent_login']);
    (new VactoryUserServiceProvider())->alter($container);

    $definition = $container->getDefinition('persistent_login.token_handler');
    $this->assertTrue($definition->hasTag('authentication_provider'));
    $this->assertTrue($definition->hasTag('event_subscriber'));
    $this->assertFalse($container->getParameter(VactoryUserServiceProvider::PERSISTENT_LOGIN_DISABLED));
  }

  /**
   * Without the persistent_login service, nothing fails.
   *
   * @covers ::alter
   */
  public function testWithoutTokenHandlerService(): void {
    $container = new ContainerBuilder();
    $container->setParameter('container.modules', ['tfa' => []]);
    (new VactoryUserServiceProvider())->alter($container);

    $this->assertFalse($container->hasDefinition('persistent_login.token_handler'));
    $this->assertTrue($container->getParameter(VactoryUserServiceProvider::PERSISTENT_LOGIN_DISABLED));
  }

  /**
   * A container with the token handler of persistent_login 2.x.
   *
   * @param string[] $modules
   *   Enabled modules.
   */
  private function container(array $modules): ContainerBuilder {
    $container = new ContainerBuilder();
    $container->setParameter('container.modules', array_fill_keys($modules, []));
    $definition = new Definition('Drupal\persistent_login\EventSubscriber\TokenHandler');
    $definition->addTag('authentication_provider', [
      'provider_id' => 'persistent_login',
      'priority' => 1,
      'global' => TRUE,
    ]);
    $definition->addTag('event_subscriber');
    $container->setDefinition('persistent_login.token_handler', $definition);
    return $container;
  }

}
