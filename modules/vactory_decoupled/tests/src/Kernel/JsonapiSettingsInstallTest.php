<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;

/**
 * The install of vactory_decoupled sets the JSON:API settings of the site.
 *
 * The module used to ship jsonapi.settings and jsonapi_extras.settings in
 * config/install; in Drupal 11.1+ that failed with PreExistingConfigException
 * when jsonapi or jsonapi_extras was installed in the same call. The values
 * are now set by hook_install(), the same as those the files gave a new site
 * (Redmine #72201).
 *
 * @group vactory_decoupled
 */
class JsonapiSettingsInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'file',
    'serialization',
    'jsonapi',
    'jsonapi_extras',
    'image',
    'options',
    'consumers',
    'simple_oauth',
  ];

  /**
   * Settings after hook_install(), the same as those of the shipped files.
   */
  public function testInstallSetsJsonapiSettings(): void {
    $this->installEntitySchema('consumer');
    $this->installConfig(['jsonapi', 'jsonapi_extras']);
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.install';

    vactory_decoupled_install(FALSE);

    $this->assertSame([
      'langcode' => 'fr',
      'read_only' => FALSE,
    ], $this->rawData('jsonapi.settings'));
    $this->assertSame([
      'include_count' => TRUE,
      'langcode' => 'fr',
      'path_prefix' => 'api',
    ], $this->rawData('jsonapi_extras.settings'));
  }

  /**
   * Returns the stored data of a simple config, sorted, without _core.
   */
  private function rawData(string $name): array {
    $data = $this->container->get('config.storage')->read($name);
    unset($data['_core']);
    ksort($data);
    return $data;
  }

}
