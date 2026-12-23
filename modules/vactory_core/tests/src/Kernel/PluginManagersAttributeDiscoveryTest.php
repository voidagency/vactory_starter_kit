<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The plugin managers of the profile discover plugins by attribute.
 *
 * A plugin manager that reads only annotations is deprecated in Drupal 11.2
 * and no longer supported in Drupal 12 ("Not supporting attribute discovery
 * in ... is deprecated"). The managers of the profile take an attribute class
 * and still read the annotation: the plugins of the profile and of the
 * projects, declared by annotation, are found as before (Redmine #73149).
 *
 * Each manager is built as its service is, with the namespace of its module
 * and that of plugins declared by attribute (fixtures/plugin_attributes).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class PluginManagersAttributeDiscoveryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system'];

  /**
   * The manager reads attributes, and the annotations as before.
   */
  #[DataProvider('managers')]
  public function testDiscovery(string $class, string $namespace, string $directory, array $arguments, array $annotated): void {
    $profile = dirname(__DIR__, 5);
    $loader = $this->container->get('class_loader');
    $loader->addPsr4($namespace . '\\', $profile . '/' . $directory);
    $loader->addPsr4('Drupal\\vactory_core_plugin_attributes\\', dirname(__DIR__, 2) . '/fixtures/plugin_attributes/src');
    $namespaces = new \ArrayObject([
      $namespace => $profile . '/' . $directory,
      'Drupal\\vactory_core_plugin_attributes' => dirname(__DIR__, 2) . '/fixtures/plugin_attributes/src',
    ]);

    // The modules are not installed: the manager keeps the plugins of a
    // provider the module handler knows.
    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('moduleExists')->willReturn(TRUE);

    $deprecations = [];
    set_error_handler(function (int $type, string $message) use (&$deprecations): bool {
      if (str_starts_with($message, 'Not supporting attribute discovery')) {
        $deprecations[] = $message;
      }
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      $services = array_map(fn($id) => $this->container->get($id), $arguments);
      $manager = new $class($namespaces, $this->container->get('cache.discovery'), $module_handler, ...$services);
      $ids = array_keys($manager->getDefinitions());
    }
    finally {
      restore_error_handler();
    }
    sort($ids);

    $this->assertSame([], $deprecations, 'The manager supports attribute discovery.');
    $expected = [...$annotated, 'attribute_test'];
    sort($expected);
    $this->assertSame($expected, $ids, 'The plugins declared by annotation and by attribute.');
  }

  /**
   * Managers, their module and the plugins the module declares by annotation.
   */
  public static function managers(): array {
    return [
      'checklist' => [
        'Drupal\\vactory_checklist\\ChecklistPluginManager',
        'Drupal\\vactory_checklist',
        'modules/vactory_checklist/src',
        [],
        [
          'dev_modules_check',
          'environment_variables_check',
          'google_console_files_check',
          'gtm_check',
          'meta_tags_field_check',
          'sitemap_file_permission_check',
          'sitemap_url_check',
          'vactory_logo_path_check',
          'widget_twig_template_check',
        ],
      ],
      'revalidator' => [
        'Drupal\\vactory_decoupled_revalidator\\RevalidatorPluginManager',
        'Drupal\\vactory_decoupled_revalidator',
        'modules/vactory_decoupled/modules/vactory_decoupled_revalidator/src',
        [],
        ['path', 'revalidator_nodes_bundles'],
      ],
      'dynamic field platforms' => [
        'Drupal\\vactory_dynamic_field\\WidgetsManager',
        'Drupal\\vactory_dynamic_field',
        'modules/vactory_dynamic_field/src',
        ['file_url_generator', 'logger.factory', 'config.factory'],
        // The platforms are provided by the other modules of the profile.
        [],
      ],
      'reminder' => [
        'Drupal\\vactory_reminder\\ReminderManager',
        'Drupal\\vactory_reminder',
        'modules/vactory_reminder/src',
        [],
        ['mail', 'sms'],
      ],
      'term result counter' => [
        'Drupal\\vactory_taxonomy_results\\TermResultCounterManager',
        'Drupal\\vactory_taxonomy_results',
        'modules/vactory_taxonomy_results/src',
        [],
        ['default'],
      ],
      'whatsapp webhook callback' => [
        'Drupal\\vactory_whatsapp\\WhatsappWebhookManager',
        'Drupal\\vactory_whatsapp',
        'modules/vactory_whatsapp/src',
        [],
        ['vactory_whatsapp_callback_example'],
      ],
      'optional modules' => [
        'Drupal\\vactory_starter_kit\\OptionalModulesManager',
        'Drupal\\vactory_starter_kit',
        'src',
        [],
        [
          'vactory_academy',
          'vactory_blog',
          'vactory_contact',
          'vactory_event',
          'vactory_faq',
          'vactory_footer',
          'vactory_glossary',
          'vactory_header',
          'vactory_job_ads',
          'vactory_mediatheque',
          'vactory_news',
          'vactory_publication',
        ],
      ],
    ];
  }

}
