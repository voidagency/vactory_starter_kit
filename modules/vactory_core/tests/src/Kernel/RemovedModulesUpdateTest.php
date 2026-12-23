<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_core\Update\RemovedModulesCleaner;
use Psr\Log\AbstractLogger;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10004 of vactory_core cleans the sites of the removed modules.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile (Redmine #71340, #71341, #71342),
 * and so did vactory_decoupled_search_ai (Redmine #71102).
 * The state of a site that still lists them is written as the module installer
 * stored it (core.extension, system.schema, settings, view, filter, role), then
 * the update runs as "drush updb" runs it, without the code of the modules.
 *
 * The config schema is checked strictly: the text format, the role and
 * core.extension that the cleanup saves must follow the schema of core. The
 * settings and the view of the removed modules have no schema anymore (their
 * code is gone, views is not installed here): they are written to the config
 * storage as such a site still has them, without the schema checker.
 *
 * The contrib module views_json_source, which vactory_wysiwyg_301to200 needed,
 * is left installed by this update. The profile no longer requires its package
 * (Redmine #72991): update 10006 runs next and uninstalls it when no view uses
 * it (see ViewsJsonSourceRemoverTest).
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class RemovedModulesUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter'];

  /**
   * Contrib module that vactory_wysiwyg_301to200 needed, left to update 10006.
   */
  private const VIEWS_JSON_SOURCE = 'views_json_source';

  /**
   * Records what the cleanup writes to the log.
   *
   * @var \Psr\Log\AbstractLogger
   */
  private AbstractLogger $logger;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/vactory_core.install';
    $this->logger = new class() extends AbstractLogger {

      /**
       * Messages with their context, in order.
       *
       * @var array[]
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
      }

    };
  }

  /**
   * Writes the state of a site that lists the removed modules.
   *
   * The site also has views_json_source, which vactory_wysiwyg_301to200
   * depended on.
   *
   * @param string $artifact_json
   *   Value of artifact_json in the settings of vactory_seo_noindex.
   */
  private function listRemovedModules(string $artifact_json = '[]'): void {
    $extension = $this->config('core.extension');
    $modules = $extension->get('module');
    foreach ([...RemovedModulesCleaner::MODULES, self::VIEWS_JSON_SOURCE] as $module) {
      $modules[$module] = 0;
      $this->container->get('keyvalue')->get('system.schema')->set($module, 8000);
    }
    $extension->set('module', $modules)->save();
    $storage = $this->container->get('config.storage');
    $storage->write('vactory_redirect.settings', ['fid' => 12]);
    $storage->write('vactory_seo_noindex.settings', ['artifact_json' => $artifact_json]);
    $storage->write(RemovedModulesCleaner::VIEW, ['id' => 'wysiwyg_301to200']);
    $this->config('filter.format.basic_html')->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => ['module' => ['vactory_wysiwyg_301to200']],
      'name' => 'Basic HTML',
      'format' => 'basic_html',
      'weight' => 0,
      'filters' => [
        'filter_html' => [
          'id' => 'filter_html',
          'provider' => 'filter',
          'status' => TRUE,
          'weight' => -10,
          'settings' => [
            'allowed_html' => '<p> <a href>',
            'filter_html_help' => TRUE,
            'filter_html_nofollow' => FALSE,
          ],
        ],
        RemovedModulesCleaner::FILTER => [
          'id' => RemovedModulesCleaner::FILTER,
          'provider' => 'vactory_wysiwyg_301to200',
          'status' => TRUE,
          'weight' => 0,
          'settings' => [],
        ],
      ],
    ])->save();
    $this->config('user.role.webmaster')->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => ['module' => ['vactory_wysiwyg_301to200', 'system']],
      'id' => 'webmaster',
      'label' => 'Webmaster',
      'weight' => 3,
      'is_admin' => FALSE,
      'permissions' => [
        'access content',
        'view wysiwyg 301 redirects log',
        'administer vactory_seo_noindex configuration',
      ],
    ])->save();
  }

  /**
   * Returns the cleanup built on the recording logger.
   */
  private function cleaner(): RemovedModulesCleaner {
    return new RemovedModulesCleaner($this->container->get('config.factory'), $this->container->get('keyvalue'), $this->logger);
  }

  /**
   * A site that lists none of the modules is left as it is.
   */
  public function testNothingListedDoesNothing(): void {
    $this->container->get('config.storage')->write('vactory_seo_noindex.settings', ['artifact_json' => '["/a"]']);
    $before = $this->config('core.extension')->get('module');

    $message = vactory_core_update_10004();

    $this->assertStringContainsString('nothing to do', (string) $message);
    $this->assertSame($before, $this->config('core.extension')->get('module'));
    $this->assertSame('["/a"]', $this->config('vactory_seo_noindex.settings')->get('artifact_json'));
    $this->assertSame([], $this->cleaner()->clean());
    $this->assertSame([], $this->logger->records);
  }

  /**
   * The removed modules are forgotten with their data, the others are not.
   *
   * The module views_json_source stays in core.extension and system.schema:
   * update 10006 handles it.
   */
  public function testListedModulesAreCleaned(): void {
    $this->listRemovedModules();

    $message = (string) vactory_core_update_10004();

    $modules = $this->config('core.extension')->get('module');
    $schema = $this->container->get('keyvalue')->get('system.schema');
    foreach (RemovedModulesCleaner::MODULES as $module) {
      $this->assertArrayNotHasKey($module, $modules);
      $this->assertFalse($schema->has($module));
    }
    $this->assertArrayHasKey('system', $modules);
    $this->assertArrayHasKey('user', $modules);
    $this->assertArrayHasKey(self::VIEWS_JSON_SOURCE, $modules);
    $this->assertTrue($schema->has(self::VIEWS_JSON_SOURCE));
    $this->assertTrue($this->config('vactory_redirect.settings')->isNew());
    $this->assertTrue($this->config('vactory_seo_noindex.settings')->isNew());
    $this->assertTrue($this->config(RemovedModulesCleaner::VIEW)->isNew());
    $format = $this->config('filter.format.basic_html');
    $this->assertNull($format->get('filters.' . RemovedModulesCleaner::FILTER));
    $this->assertNotNull($format->get('filters.filter_html'));
    $this->assertSame([], $format->get('dependencies.module'));
    $role = $this->config('user.role.webmaster');
    $this->assertSame(['access content'], $role->get('permissions'));
    $this->assertSame(['system'], $role->get('dependencies.module'));
    $this->assertStringContainsString('core.extension', $message);
  }

  /**
   * A second run finds nothing to do.
   */
  public function testSecondRunDoesNothing(): void {
    $this->listRemovedModules();
    $this->cleaner()->clean();
    $this->logger->records = [];

    $this->assertSame([], $this->cleaner()->clean());
    $this->assertSame([], $this->logger->records);
  }

  /**
   * An empty list of paths is deleted without a warning.
   */
  public function testEmptyNoindexListIsNotLogged(): void {
    $this->listRemovedModules('[]');

    $this->cleaner()->clean();

    $this->assertSame(['notice'], array_column($this->logger->records, 'level'));
    $this->assertTrue($this->config('vactory_seo_noindex.settings')->isNew());
  }

  /**
   * The paths of vactory_seo_noindex are logged and their settings kept.
   */
  public function testNoindexPathsAreLoggedAndKept(): void {
    $this->listRemovedModules('["/mentions-legales","/espace-client"]');

    $this->cleaner()->clean();

    $warnings = array_values(array_filter($this->logger->records, static fn (array $record) => $record['level'] === 'warning'));
    $this->assertCount(1, $warnings);
    $this->assertSame(2, $warnings[0]['context']['@count']);
    $this->assertSame('/mentions-legales, /espace-client', $warnings[0]['context']['@paths']);
    $this->assertStringContainsString('Metatag', $warnings[0]['message']);
    $this->assertSame('["/mentions-legales","/espace-client"]', $this->config('vactory_seo_noindex.settings')->get('artifact_json'));
    $this->assertTrue($this->config('vactory_redirect.settings')->isNew());
    $this->assertArrayNotHasKey('vactory_seo_noindex', $this->config('core.extension')->get('module'));
  }

  /**
   * A value that is not a JSON list is not lost either.
   */
  public function testUnreadableNoindexValueIsLoggedAndKept(): void {
    $this->listRemovedModules('not json');

    $this->cleaner()->clean();

    $warnings = array_values(array_filter($this->logger->records, static fn (array $record) => $record['level'] === 'warning'));
    $this->assertCount(1, $warnings);
    $this->assertSame('not json', $warnings[0]['context']['@paths']);
    $this->assertSame('not json', $this->config('vactory_seo_noindex.settings')->get('artifact_json'));
  }

  /**
   * A module listed only by its schema version is forgotten too.
   */
  public function testModuleListedOnlyInSystemSchema(): void {
    $this->container->get('keyvalue')->get('system.schema')->set('vactory_redirect', 8000);

    $report = $this->cleaner()->clean();

    $this->assertNotEmpty($report);
    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('vactory_redirect'));
  }

  /**
   * Updates 10004 then 10006, as drush updb runs them after composer install.
   *
   * The package views_json_source left with the profile, so its code is gone
   * (module list service replaced by a stub, the rest of the container is
   * real). Once 10004 has deleted the view of
   * vactory_wysiwyg_301to200, no view uses views_json_source: 10006 removes
   * it. A view of the site built on it keeps it.
   */
  public function testViewsJsonSourceAfterTheCleanup(): void {
    foreach (['removed' => FALSE, 'kept' => TRUE] as $case => $site_view) {
      $this->listRemovedModules();
      if ($site_view) {
        $this->container->get('config.storage')->write('views.view.agences', [
          'status' => TRUE,
          'dependencies' => ['module' => [self::VIEWS_JSON_SOURCE]],
          'id' => 'agences',
          'base_table' => 'json',
        ]);
      }
      vactory_core_update_10004();
      $list = $this->createMock(ModuleExtensionList::class);
      $list->method('exists')->willReturn(FALSE);
      $installer = $this->createMock(ModuleInstallerInterface::class);
      $installer->expects($this->never())->method('uninstall');

      $this->container->set('extension.list.module', $list);
      $this->container->set('module_installer', $installer);

      $message = (string) vactory_core_update_10006();

      $this->assertSame($site_view, array_key_exists(self::VIEWS_JSON_SOURCE, $this->config('core.extension')->get('module')), $case);
      $this->assertSame($site_view, $this->container->get('keyvalue')->get('system.schema')->has(self::VIEWS_JSON_SOURCE), $case);
      $this->assertStringContainsString($site_view ? 'kept' : 'removed from core.extension', $message, $case);
    }
  }

  /**
   * The site that enabled vactory_decoupled_search_ai, then 10004 and 10007.
   *
   * Its code is gone with the module (Redmine #71102), as is the code of the
   * modules of drupal/openai and voidagency/search_api_ai that it needed: the
   * packages left with the profile (module list service replaced by a stub,
   * the rest of the container is real). Update 10004 forgets the module of the
   * profile, update 10007 the contrib modules, and no module of the site is
   * left without its code.
   */
  public function testSearchAiSiteIsCleaned(): void {
    $contrib = ['openai', 'openai_embeddings', 'search_api_ai', 'search_api_pinecone'];
    $extension = $this->config('core.extension');
    $modules = $extension->get('module');
    foreach (['vactory_decoupled_search_ai', ...$contrib] as $module) {
      $modules[$module] = 0;
      $this->container->get('keyvalue')->get('system.schema')->set($module, 8000);
    }
    $extension->set('module', $modules)->save();
    $list = $this->createMock(ModuleExtensionList::class);
    $list->method('exists')->willReturn(FALSE);
    $this->container->set('extension.list.module', $list);

    $message = (string) vactory_core_update_10004();
    $this->assertArrayNotHasKey('vactory_decoupled_search_ai', $this->config('core.extension')->get('module'));
    $this->assertStringContainsString('vactory_decoupled_search_ai', $message);
    vactory_core_update_10007();

    $left = $this->config('core.extension')->get('module');
    $schema = $this->container->get('keyvalue')->get('system.schema');
    foreach (['vactory_decoupled_search_ai', ...$contrib] as $module) {
      $this->assertArrayNotHasKey($module, $left, $module);
      $this->assertFalse($schema->has($module), $module);
    }
    foreach (self::$modules as $module) {
      $this->assertArrayHasKey($module, $left, $module);
    }
  }

}
