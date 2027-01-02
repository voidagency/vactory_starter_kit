<?php

namespace Drupal\Tests\vactory_otp\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The update hook empties the API key of the site template only.
 *
 * Sites installed from the config of the project template received the same
 * API key of vactory_otp. drush updb removes that value, and keeps a key set
 * by the site (Redmine #73165). The template key itself is not in the test:
 * the helper is run with the hash of a test key.
 *
 * @group vactory_otp
 */
#[RunTestsInSeparateProcesses]
class TemplateApiKeyUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'filter',
    'vactory_sms_sender',
    'vactory_otp',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'filter', 'vactory_otp']);
    $this->container->get('module_handler')->loadInclude('vactory_otp', 'install');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    unset($GLOBALS['config']['vactory_otp.settings']);
    parent::tearDown();
  }

  /**
   * Stores the API key in the config, as the site did.
   */
  private function storeKey(string $key): void {
    $this->config('vactory_otp.settings')->set('api_key', $key)->save();
  }

  /**
   * The API key stored in the config, without settings.php.
   */
  private function storedKey(): string {
    return $this->container->get('config.storage')->read('vactory_otp.settings')['api_key'];
  }

  /**
   * The update is pending on a site with the module (drush updb runs it).
   */
  public function testUpdatePending(): void {
    $registry = $this->container->get('update.update_hook_registry');
    $registry->setInstalledVersion('vactory_otp', 9501);
    $this->assertContains(10001, $registry->getAvailableUpdates('vactory_otp'));
    // 10002: validity of the OTP codes (Redmine #73621).
    // 10003: default mail subject, body and cooldown (Redmine #73622).
    $this->assertSame([10001, 10002, 10003], array_values(array_filter(
      $registry->getAvailableUpdates('vactory_otp'),
      fn (int $version) => $version > 9501,
    )));
  }

  /**
   * A key with one of the known hashes is emptied.
   */
  public function testKnownKeyEmptied(): void {
    $this->storeKey('template-key');
    $this->assertTrue(_vactory_otp_clear_known_api_key([hash('sha256', 'other-key'), hash('sha256', 'template-key')]));
    $this->assertSame('', $this->storedKey());
  }

  /**
   * A key set by the site, or no key, is left as it is.
   */
  public function testSiteKeyKept(): void {
    $this->assertFalse(_vactory_otp_clear_known_api_key([hash('sha256', '')]));
    $this->assertSame('', $this->storedKey());

    $this->storeKey('site-key');
    $this->assertFalse(_vactory_otp_clear_known_api_key([hash('sha256', 'template-key')]));
    $this->assertSame('site-key', $this->storedKey());

    $this->assertSame('The API key of vactory_otp is not the one of the site template: nothing to do.', (string) vactory_otp_update_10001());
    $this->assertSame('site-key', $this->storedKey());
  }

  /**
   * The key of settings.php does not count: only the stored key is compared.
   */
  public function testSettingsKeyIgnored(): void {
    $this->storeKey('site-key');
    $GLOBALS['config']['vactory_otp.settings']['api_key'] = 'template-key';
    $this->container->get('config.factory')->reset();
    $this->assertFalse(_vactory_otp_clear_known_api_key([hash('sha256', 'template-key')]));
    $this->assertSame('site-key', $this->storedKey());
  }

}
