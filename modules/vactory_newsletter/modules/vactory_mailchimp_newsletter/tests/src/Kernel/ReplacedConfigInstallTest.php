<?php

namespace Drupal\Tests\vactory_mailchimp_newsletter\Kernel;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Serialization\Yaml;
use Drupal\KernelTests\KernelTestBase;

/**
 * The install of the module keeps the Mailchimp settings of the site.
 *
 * The module writes mailchimp.settings and the newsletter webform of
 * vactory_newsletter at install (config/replace, Redmine #72205). A config
 * already changed on the site, a Mailchimp API key for example, is kept; a
 * config as its module installed it is replaced, as the shipped files did.
 *
 * @group vactory_mailchimp_newsletter
 */
class ReplacedConfigInstallTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Config installed with these modules whose keys have no schema. Only
   * those: the config the module replaces is checked.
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
    // Optional module, not checked by ShippedConfigSchemaTest on a new site
    // (Redmine #72224).
    'views.view.newsletter',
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
  protected function setUp(): void {
    parent::setUp();
    if (version_compare(\Drupal::VERSION, '11.1', '<')) {
      // Drupal 10 installs one module per call: the optional config of the
      // profile (media displays) would come before vactory_field, which a
      // site install does not do. The Drupal 10 path is checked on a site
      // (Redmine #72205).
      $this->markTestSkipped('Drupal 11.1+ only: module install outside a site install.');
    }
    // The modules live in the profile: they are only discovered when the
    // profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user']);
    // Dependencies of the config of the module, not declared by it (Redmine
    // #71392), then the modules whose config it replaces.
    $this->container->get('module_installer')->install([
      'node',
      'language',
      'content_translation',
      'menu_ui',
      'scheduler',
      'better_exposed_filters',
      'viewsreference',
      'vactory_field',
      'vactory_paragraphs',
    ]);
    $this->container->get('module_installer')->install(['mailchimp', 'vactory_newsletter']);
  }

  /**
   * Settings already changed on the site are kept.
   */
  public function testChangedConfigIsKept(): void {
    $this->config('mailchimp.settings')->set('api_key', 'site-key-us1')->save();
    $this->config('webform.webform.newsletter')->set('title', 'Site newsletter')->save();

    $this->container->get('module_installer')->install(['vactory_mailchimp_newsletter']);

    $this->assertSame('site-key-us1', $this->config('mailchimp.settings')->get('api_key'));
    $this->assertSame('Site newsletter', $this->config('webform.webform.newsletter')->get('title'));
  }

  /**
   * Config as its module installed it is replaced by that of the module.
   */
  public function testDefaultConfigIsReplaced(): void {
    $this->container->get('module_installer')->install(['vactory_mailchimp_newsletter']);

    $dir = $this->container->get('extension.list.module')->getPath('vactory_mailchimp_newsletter') . '/config/replace';
    foreach (['mailchimp.settings', 'webform.webform.newsletter'] as $name) {
      $shipped = Yaml::decode(file_get_contents("$dir/$name.yml"));
      $active = $this->container->get('config.storage')->read($name);
      $this->assertSame(Crypt::hashBase64(serialize($shipped)), $active['_core']['default_config_hash'], $name);
    }
    $this->assertSame('', $this->config('mailchimp.settings')->get('api_key'));
    $this->assertSame(['vactory_webform_mailchimp_handler'], $this->config('webform.webform.newsletter')->get('dependencies.module'));
  }

}
