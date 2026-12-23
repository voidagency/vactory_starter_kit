<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;

/**
 * The update adds the missing keys of the JSON:API settings.
 *
 * A site installed from the files that vactory_decoupled shipped has
 * jsonapi.settings and jsonapi_extras.settings without the retry delay of
 * maintenance mode and without the two booleans of jsonapi_extras: in
 * maintenance mode, JSON:API answered "Retry-After: 0" with a PHP warning
 * (Redmine #72206). The update adds the missing keys, and keeps the others.
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class JsonapiSettingsUpdateTest extends KernelTestBase {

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
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'jsonapi', 'jsonapi_extras']);
    // The module is not enabled (its dependencies are heavy): its update.
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.install';
  }

  /**
   * Settings of a site installed before: only the shipped keys.
   */
  protected function setSettingsOfAnOldSite(array $jsonapi = []): void {
    $storage = $this->container->get('config.storage');
    $storage->write('jsonapi.settings', $jsonapi + [
      'langcode' => 'fr',
      'read_only' => FALSE,
    ]);
    $storage->write('jsonapi_extras.settings', [
      'path_prefix' => 'api',
      'include_count' => TRUE,
      'langcode' => 'fr',
    ]);
    $this->container->get('config.factory')->reset();
  }

  /**
   * Missing keys added; JSON:API in maintenance mode sends a retry delay.
   */
  public function testUpdateAddsMissingKeys(): void {
    $this->setSettingsOfAnOldSite();

    vactory_decoupled_update_10204();

    $config_factory = $this->container->get('config.factory');
    $this->assertSame([
      'langcode' => 'fr',
      'maintenance_header_retry_seconds' => ['min' => 5, 'max' => 10],
      'read_only' => FALSE,
    ], $this->rawData('jsonapi.settings'));
    $this->assertSame([
      'default_disabled' => FALSE,
      'include_count' => TRUE,
      'langcode' => 'fr',
      'path_prefix' => 'api',
      'validate_configuration_integrity' => FALSE,
    ], $this->rawData('jsonapi_extras.settings'));

    // Maintenance mode: the JSON:API answer asks to retry in 5 to 10 seconds.
    $this->container->get('state')->set('system.maintenance_mode', TRUE);
    // The prefix of the routes is set when the container is built: "jsonapi"
    // here (the site prefix, "api", would need a container rebuild).
    $request = Request::create('/jsonapi');
    $response = $this->container->get('http_kernel')->handle($request);
    $this->assertSame(503, $response->getStatusCode());
    $this->assertSame('application/vnd.api+json', $response->headers->get('Content-Type'));
    $retry_after = (int) $response->headers->get('Retry-After');
    $this->assertGreaterThanOrEqual(5, $retry_after);
    $this->assertLessThanOrEqual(10, $retry_after);
  }

  /**
   * A value set by the site is kept.
   */
  public function testUpdateKeepsExistingValues(): void {
    $this->setSettingsOfAnOldSite(['maintenance_header_retry_seconds' => ['min' => 30, 'max' => 60]]);
    $this->config('jsonapi_extras.settings')->set('validate_configuration_integrity', TRUE)->save();

    vactory_decoupled_update_10204();

    $this->assertSame(['min' => 30, 'max' => 60], $this->config('jsonapi.settings')->get('maintenance_header_retry_seconds'));
    $this->assertTrue($this->config('jsonapi_extras.settings')->get('validate_configuration_integrity'));
    $this->assertFalse($this->config('jsonapi_extras.settings')->get('default_disabled'));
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
