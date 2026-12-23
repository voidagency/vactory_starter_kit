<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The http_client service built by vactory_core.
 *
 * The test module has a hook_entity_type_build() that needs http_client and
 * a config override that needs the entity type manager, as rate 3.3 and
 * symfony_mailer do: building http_client must not read overridden
 * configuration (Redmine #72270).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class HttpClientSslVerificationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'path_alias',
    'block',
    'twig_tweak',
    'simplify_menu',
    'vactory_core',
    'vactory_core_http_client_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['vactory_core.global_config']);
    parent::tearDown();
  }

  /**
   * Entity types are built while http_client is built for the first time.
   */
  public function testEntityTypeBuildWithConfigOverride(): void {
    $this->container->set('http_client', NULL);
    $this->container->get('config.factory')->reset('vactory_core.global_config');
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->clearCachedDefinitions();

    $this->assertArrayHasKey('user', $entity_type_manager->getDefinitions());
    $this->assertNotNull($this->container->get('vactory_core_http_client_test.http_consumer'));
  }

  /**
   * SSL verification is on by default.
   */
  public function testVerifiedByDefault(): void {
    $this->assertSame(TRUE, $this->verifySent());
  }

  /**
   * SSL verification is off when the Vactory setting says so.
   */
  public function testDisabledBySetting(): void {
    $this->config('vactory_core.global_config')->set('http_client_ssl_verification', FALSE)->save();
    $this->assertSame(FALSE, $this->verifySent());
  }

  /**
   * SSL verification is off when settings.php overrides the setting.
   */
  public function testDisabledBySettingsOverride(): void {
    $GLOBALS['config']['vactory_core.global_config']['http_client_ssl_verification'] = FALSE;
    $this->container->get('config.factory')->reset('vactory_core.global_config');
    $this->assertSame(FALSE, $this->verifySent());
  }

  /**
   * The setting is read when the request is sent.
   */
  public function testSettingReadAtRequestTime(): void {
    $this->container->get('http_client');
    $this->config('vactory_core.global_config')->set('http_client_ssl_verification', FALSE)->save();
    $this->assertSame(FALSE, $this->verifySent());
  }

  /**
   * Sends a request through the http_client service.
   *
   * @return mixed
   *   The "verify" option the shared handler stack received.
   */
  protected function verifySent() {
    $this->container->get('http_client')->request('GET', 'https://example.com');
    $options = $this->container->get('vactory_core_http_client_test.recorder')->options;
    return end($options)['verify'];
  }

}
