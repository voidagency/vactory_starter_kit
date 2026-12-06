<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;

/**
 * Installing vactory_decoupled with jsonapi sets the JSON:API settings.
 *
 * The module used to ship jsonapi.settings and jsonapi_extras.settings in
 * config/install. Drupal 11.1+ installs several modules per call: with
 * jsonapi in the same call, the install failed with
 * PreExistingConfigException. The values are now set by hook_install(), the
 * same as those the files gave a new site (Redmine #72201).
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
  ];

  /**
   * {@inheritdoc}
   *
   * The settings given to a new site lack keys of their schema, as the
   * shipped files did (Redmine #72206); the dependencies of the module ship
   * config without schema.
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    // The memory cache of kernel tests serializes what it stores: the JSON:API
    // resource types of jsonapi_extras hold services. Not cached here.
    if ($container->hasDefinition('cache.jsonapi_resource_types')) {
      $container->register('cache.jsonapi_resource_types', NullBackend::class)
        ->addArgument('jsonapi_resource_types');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: it is only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      // Drupal 10 installs one module per call: no grouped install. Here the
      // optional config of the profile would also come before vactory_field
      // (media displays), which a site install does not do. The values of a
      // new Drupal 10 site are checked by a site install (Redmine #72201).
      $this->markTestSkipped('Drupal 11.1+ only: grouped module install.');
    }
    $this->installConfig(['system', 'user']);
    // The dependencies of vactory_decoupled that do not need jsonapi. Features
    // is not among them: in a site install it is in the same call as jsonapi,
    // before its config installer replaces the one of core.
    $this->container->get('module_installer')->install([
      'decoupled_router',
      'simple_oauth',
      'simple_oauth_password_grant',
      'vactory_api_key_auth',
      'media',
      // Needed by the config of vactory_paragraphs, not declared there.
      'viewsreference',
      'vactory_paragraphs',
      'social_auth',
      'vactory_decoupled_breadcrumb',
      'user_registrationpassword',
      'ultimate_cron',
      'vactory_dynamic_field_dummy',
      // Needed by the JSON:API resources of vactory_decoupled; installed by
      // the profile in a site install.
      'backup_migrate',
      'captcha',
      'editor',
      'file_entity',
      'shortcut',
    ]);
    $module_handler = $this->container->get('module_handler');
    $this->assertFalse($module_handler->moduleExists('jsonapi'));
    $this->assertFalse($module_handler->moduleExists('features'));
  }

  /**
   * One install call, as Drupal 11.1+ does in a site install.
   */
  public function testInstallInOneCallSetsJsonapiSettings(): void {
    $this->container->get('module_installer')->install(['jsonapi', 'jsonapi_extras', 'vactory_decoupled']);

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
