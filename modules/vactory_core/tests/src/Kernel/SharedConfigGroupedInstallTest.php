<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Cache\NullBackend;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\Entity\EntityViewMode;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;

/**
 * Modules that shared a config install together in one call.
 *
 * Since Drupal 11.1 the module installer installs several modules per call.
 * A module that shipped in config/install the config of another module, or
 * the same config as another module, failed with PreExistingConfigException
 * when both were in the same call (Redmine #72205). Each pair is installed
 * here in one call, Features not installed (as in a site install, before
 * Features replaces the config installer), and the final values are those a
 * new Drupal 10 site got.
 *
 * @group vactory_core
 */
class SharedConfigGroupedInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Config installed with these modules whose keys have no schema. Only
   * those: the config these modules share, the subject of this test, is
   * checked, the files of config/replace included.
   */
  protected static $configSchemaCheckerExclusions = [
    // Listed in vactory_core/tests/fixtures/shipped-config-missing-schema.txt
    // (Redmine #71770).
    'core.entity_form_display.paragraph.vactory_component.default',
    'core.entity_form_display.paragraph.vactory_paragraph_block.default',
    'core.entity_form_display.paragraph.vactory_paragraph_multi_template.default',
    'core.entity_form_display.paragraph.views_reference.default',
    'field.field.block_content.vactory_block_component.field_dynamic_block_components',
    'field.field.paragraph.vactory_component.field_vactory_component',
    'field.field.paragraph.vactory_paragraph_tab.field_tab_templates',
    'vactory_dynamic_field.settings',
    // Open Graph tags: their schema comes with metatag_open_graph, not
    // installed here.
    'metatag.metatag_defaults.node',
    // Optional modules, not checked by ShippedConfigSchemaTest on a new site
    // (Redmine #72224).
    'node.type.vactory_post',
    'vactory_social_network.settings',
    'views.view.newsletter',
    'views.view.vactory_social_network',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
  ];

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
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      // Drupal 10 installs one module per call: no grouped install. The
      // values of a new Drupal 10 site are checked by a site install
      // (Redmine #72205).
      $this->markTestSkipped('Drupal 11.1+ only: grouped module install.');
    }
    // The modules live in the profile: they are only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
  }

  /**
   * Vactory JSON:API Extras with JSON:API Include.
   */
  public function testJsonapiInclude(): void {
    $this->install(['jsonapi_include', 'vactory_jsonapi_extras']);
    $data = ['use_include_query' => TRUE];
    $this->assertSame($data, $this->rawData('jsonapi_include.settings'));
    $this->assertSame(Crypt::hashBase64(serialize($data)), $this->defaultConfigHash('jsonapi_include.settings'));
  }

  /**
   * Vactory Mailchimp Newsletter with Mailchimp and Vactory Newsletter.
   */
  public function testMailchimpNewsletter(): void {
    $this->installFirst([
      'language',
      'content_translation',
      'menu_ui',
      'scheduler',
      'better_exposed_filters',
      'viewsreference',
      'vactory_field',
      'vactory_paragraphs',
    ]);
    $this->install(['mailchimp', 'vactory_newsletter', 'vactory_mailchimp_newsletter']);
    // The values of vactory_mailchimp_newsletter replace those of mailchimp
    // and vactory_newsletter, as on a new Drupal 10 site.
    $dir = $this->container->get('extension.list.module')->getPath('vactory_mailchimp_newsletter') . '/config/replace';
    $settings = $this->readFile("$dir/mailchimp.settings.yml");
    $this->assertSame(Crypt::hashBase64(serialize($settings)), $this->defaultConfigHash('mailchimp.settings'));
    ksort($settings);
    $this->assertSame($settings, $this->rawData('mailchimp.settings'));
    $webform = $this->readFile("$dir/webform.webform.newsletter.yml");
    $this->assertSame(Crypt::hashBase64(serialize($webform)), $this->defaultConfigHash('webform.webform.newsletter'));
    $this->assertSame($webform['elements'], $this->rawData('webform.webform.newsletter')['elements']);
    $this->assertSame(['vactory_webform_mailchimp_handler'], $this->rawData('webform.webform.newsletter')['dependencies']['module']);
  }

  /**
   * Vactory Field with Vactory Media Image Focal Point.
   */
  public function testMediaImageFormDisplay(): void {
    $this->install(['vactory_field', 'vactory_media_image_focal_point']);
    // Shipped by vactory_field. The profile ships it too, in config/optional:
    // its data replaces that of the modules (image widget), as on a new
    // Drupal 10 site.
    $display = $this->rawData('core.entity_form_display.media.image.default');
    $this->assertSame('image_image', $display['content']['field_media_image']['type']);
  }

  /**
   * Vactory Social Network with Vactory Field and Vactory NTCC.
   */
  public function testSocialNetwork(): void {
    $this->installFirst([
      'language',
      'content_translation',
      'menu_ui',
      'jsonapi_extras',
      'better_exposed_filters',
      'vactory_views',
    ]);
    // Shipped in config/install by the profile.
    EntityViewMode::create([
      'id' => 'node.masonry',
      'targetEntityType' => 'node',
      'label' => 'Masonry',
    ])->save();
    $this->install(['vactory_field', 'vactory_ntcc', 'vactory_social_network']);
    $this->assertTrue($this->container->get('module_handler')->moduleExists('vactory_social_network'));
    // Kept by vactory_ntcc: the flag applies to every content type.
    $this->assertSame([], $this->rawData('flag.flag.liked_content')['bundles']);
    $storage = $this->rawData('field.storage.node.field_vactory_tags');
    $this->assertSame('taxonomy_term', $storage['settings']['target_type']);
  }

  /**
   * Returns the data of a YAML file.
   */
  private function readFile(string $path): array {
    return Yaml::decode(file_get_contents($path));
  }

  /**
   * Installs, before the tested call, what a site install has already done.
   *
   * Dependencies of the config of the modules, not declared by them.
   */
  private function installFirst(array $modules): void {
    $this->container->get('module_installer')->install(array_merge(['node'], $modules));
  }

  /**
   * Installs modules in one call, as Drupal 11.1+ does in a site install.
   */
  private function install(array $modules): void {
    $this->container->get('module_installer')->install($modules);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('features'));
  }

  /**
   * Returns the default config hash stored with a config.
   */
  private function defaultConfigHash(string $name): ?string {
    return $this->container->get('config.storage')->read($name)['_core']['default_config_hash'] ?? NULL;
  }

  /**
   * Returns the stored data of a config, sorted, without _core and uuid.
   */
  private function rawData(string $name): array {
    $data = $this->container->get('config.storage')->read($name);
    unset($data['_core'], $data['uuid']);
    ksort($data);
    return $data;
  }

}
