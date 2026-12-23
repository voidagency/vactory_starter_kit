<?php

namespace Drupal\Tests\vactory_sso\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * No identity provider value stays in oauth_login_oauth2.settings.
 *
 * The "Test configuration" of oauth_login_oauth2 saves what the identity
 * provider returns for the administrator who tests, with the same calls as
 * below; that controller ends with exit() and cannot run in a test. Only the
 * attribute names, which the mapping form lists, are kept (Redmine #73039).
 *
 * @group vactory_sso
 */
#[RunTestsInSeparateProcesses]
class IdpAttributesConfigTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'oauth_login_oauth2',
    'vactory_sso',
  ];

  /**
   * {@inheritdoc}
   *
   * The schema of oauth_login_oauth2 3.1.1 types these keys as strings, and
   * lacks "_core": the 2.x shape (a mapping) still found on sites fails it.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * Claims of the administrator who tests, as flattened by the controller.
   */
  private const CLAIMS = [
    'sub' => 'f3c1-77aa',
    'email' => 'admin@example.com',
    'given_name' => 'Jane',
    'email_verified' => TRUE,
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setInstallProfile('vactory_starter_kit');
    $this->config('oauth_login_oauth2.settings')
      ->set('miniorange_oauth_client_attr_list_from_server', '')
      ->set('miniorange_oauth_client_show_attr_list_from_server', '')
      ->save();
  }

  /**
   * The test of the configuration keeps the names, not the values.
   */
  public function testTestConfigurationKeepsNamesOnly(): void {
    // Same calls as miniorange_oauth_clientController (test_sso branch).
    $encoded = json_encode(self::CLAIMS);
    $this->container->get('config.factory')->getEditable('oauth_login_oauth2.settings')
      ->set('miniorange_oauth_client_attr_list_from_server', $encoded)
      ->set('miniorange_oauth_client_show_attr_list_from_server', $encoded)
      ->save();

    $expected = ['sub' => '', 'email' => '', 'given_name' => '', 'email_verified' => ''];
    $this->assertSame($expected, $this->savedAttributes('miniorange_oauth_client_attr_list_from_server'));
    $this->assertSame($expected, $this->savedAttributes('miniorange_oauth_client_show_attr_list_from_server'));
    // What the config storage holds, hence what an export writes.
    $stored = $this->container->get('config.storage')->read('oauth_login_oauth2.settings');
    $this->assertStringNotContainsString('admin@example.com', serialize($stored));
  }

  /**
   * Other keys of the config are saved as given.
   */
  public function testOtherKeysUnchanged(): void {
    $this->config('oauth_login_oauth2.settings')
      ->set('miniorange_oauth_client_email_attr_val', 'email')
      ->set('miniorange_auth_client_client_id', 'drupal')
      ->save();
    $config = $this->config('oauth_login_oauth2.settings');
    $this->assertSame('email', $config->get('miniorange_oauth_client_email_attr_val'));
    $this->assertSame('drupal', $config->get('miniorange_auth_client_client_id'));
  }

  /**
   * The update empties values saved before, in 3.x and 2.x shapes.
   *
   * A 2.x mapping under a key typed as a string cannot be saved again:
   * without the update, any save of the config fails on such a site.
   */
  public function testUpdateEmptiesExistingValues(): void {
    // Written as before the update: straight to the storage, no event.
    $storage = $this->container->get('config.storage');
    $data = $storage->read('oauth_login_oauth2.settings');
    $data['miniorange_oauth_client_attr_list_from_server'] = ['sub' => 'f3c1-77aa', 'email' => 'admin@example.com'];
    $data['miniorange_oauth_client_show_attr_list_from_server'] = json_encode(self::CLAIMS);
    $storage->write('oauth_login_oauth2.settings', $data);
    $this->container->get('config.factory')->reset('oauth_login_oauth2.settings');

    $this->container->get('module_handler')->loadInclude('vactory_sso', 'install');
    vactory_sso_update_10001();

    $stored = $storage->read('oauth_login_oauth2.settings');
    // The 2.x mapping becomes the JSON text that 3.x reads and its schema
    // accepts.
    $this->assertSame(['sub' => '', 'email' => ''], json_decode($stored['miniorange_oauth_client_attr_list_from_server'], TRUE));
    $this->assertSame(['sub' => '', 'email' => '', 'given_name' => '', 'email_verified' => ''], json_decode($stored['miniorange_oauth_client_show_attr_list_from_server'], TRUE));
  }

  /**
   * Decoded attribute list saved under a key.
   */
  private function savedAttributes(string $key): array {
    return json_decode($this->config('oauth_login_oauth2.settings')->get($key), TRUE);
  }

}
