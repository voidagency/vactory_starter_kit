<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_core\Update\RemovedModulesCleaner;
use Psr\Log\AbstractLogger;

/**
 * Update 10004 of vactory_core cleans the sites of the three removed modules.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile (Redmine #71340, #71341, #71342).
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
 * stays in the profile: the update leaves it installed.
 *
 * @group vactory_core
 */
class RemovedModulesUpdateTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'filter'];

  /**
   * Contrib module that vactory_wysiwyg_301to200 needed, kept in the profile.
   */
  private const KEPT_MODULE = 'views_json_source';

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
   * Writes the state of a site that lists the three modules.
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
    foreach ([...RemovedModulesCleaner::MODULES, self::KEPT_MODULE] as $module) {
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
   * The three modules are forgotten with their data, the others are not.
   *
   * The module views_json_source stays in core.extension and system.schema:
   * its package is still in the profile.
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
    $this->assertArrayHasKey(self::KEPT_MODULE, $modules);
    $this->assertTrue($schema->has(self::KEPT_MODULE));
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

}
