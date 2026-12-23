<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorException;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_core\Update\ViewsJsonSourceRemover;
use Psr\Log\AbstractLogger;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10006 of vactory_core uninstalls views_json_source if no view uses it.
 *
 * The profile no longer requires drupal/views_json_source (Redmine #72991).
 * The state of a site is written as the module installer stored it
 * (core.extension, system.schema, settings, views), then the update runs.
 *
 * Every case runs the update function, as drush updb does, with the services
 * of the container. Whether the code of the module is there depends on the
 * project (the package left with the profile, unless the project requires it):
 * only the module list and the module installer services are replaced by
 * stubs, so that both cases run the same way here and in the CI, where the
 * package is no longer installed. testRealServices() runs without stubs: the
 * real module installer where the code is there, the stored data otherwise.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ViewsJsonSourceRemoverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * The sample view of views_json_source has no complete schema (contrib).
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['views.view.views_json_source'];

  /**
   * Records what the update writes to the log.
   *
   * @var \Psr\Log\AbstractLogger
   */
  private AbstractLogger $logger;

  /**
   * Modules passed to the module installer, one entry per call.
   *
   * @var array[]
   */
  private array $uninstalled = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/vactory_core.install';
    $this->logger = new class() extends AbstractLogger {

      /**
       * Messages with their level, in order.
       *
       * @var array[]
       */
      public array $records = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if (($context['channel'] ?? NULL) === 'vactory_core') {
          $this->records[] = ['level' => $level, 'message' => (string) $message];
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($this->logger);
  }

  /**
   * Writes the state of a site where views_json_source is installed.
   *
   * Its settings and its disabled sample view are written as the module
   * installer writes them.
   */
  private function installViewsJsonSource(): void {
    $extension = $this->config('core.extension');
    $modules = $extension->get('module');
    $modules[ViewsJsonSourceRemover::MODULE] = 0;
    $extension->set('module', $modules)->save();
    $this->container->get('keyvalue')->get('system.schema')->set(ViewsJsonSourceRemover::MODULE, 8000);
    $storage = $this->container->get('config.storage');
    $storage->write(ViewsJsonSourceRemover::SETTINGS, ['cache_ttl' => 3600]);
    $this->writeView('views_json_source', FALSE, ['views_json_source'], 'json');
    $this->writeView('content', TRUE, ['node', 'user'], 'node_field_data');
  }

  /**
   * Writes a view to the config storage.
   */
  private function writeView(string $id, bool $status, array $modules, string $base_table): void {
    $this->container->get('config.storage')->write('views.view.' . $id, [
      'status' => $status,
      'dependencies' => ['module' => $modules],
      'id' => $id,
      'base_table' => $base_table,
    ]);
  }

  /**
   * Runs update 10006, with or without the code of the module.
   *
   * @return string
   *   The message of the update.
   */
  private function update(bool $has_code, ?\Exception $exception = NULL, bool $result = TRUE): string {
    $list = $this->createMock(ModuleExtensionList::class);
    $list->method('exists')->willReturnCallback(static fn (string $module) => $has_code && $module === ViewsJsonSourceRemover::MODULE);
    $installer = $this->createMock(ModuleInstallerInterface::class);
    $installer->method('uninstall')->willReturnCallback(function (array $modules, bool $dependents) use ($exception, $result) {
      $this->uninstalled[] = [$modules, $dependents];
      if ($exception) {
        throw $exception;
      }
      return $result;
    });
    $this->container->set('extension.list.module', $list);
    $this->container->set('module_installer', $installer);
    return (string) vactory_core_update_10006();
  }

  /**
   * Asserts that the module is still listed by the site.
   */
  private function assertStillListed(): void {
    $this->assertArrayHasKey(ViewsJsonSourceRemover::MODULE, $this->config('core.extension')->get('module'));
    $this->assertTrue($this->container->get('keyvalue')->get('system.schema')->has(ViewsJsonSourceRemover::MODULE));
    $this->assertFalse($this->config(ViewsJsonSourceRemover::SETTINGS)->isNew());
  }

  /**
   * A site without the module is left as it is, through the update itself.
   */
  public function testNotInstalledDoesNothing(): void {
    $this->writeView('content', TRUE, ['node'], 'node_field_data');
    $before = $this->config('core.extension')->get('module');

    $message = (string) vactory_core_update_10006();

    $this->assertStringContainsString('nothing to do', $message);
    $this->assertSame($before, $this->config('core.extension')->get('module'));
    $this->assertStringContainsString('nothing to do', $this->update(TRUE));
    $this->assertSame([], $this->uninstalled);
    $this->assertSame([], $this->logger->records);
  }

  /**
   * With its code there and no view using it, the module is uninstalled.
   *
   * The disabled sample view of the module does not count.
   */
  public function testUnusedModuleIsUninstalled(): void {
    $this->installViewsJsonSource();

    $message = $this->update(TRUE);

    $this->assertSame([[[ViewsJsonSourceRemover::MODULE], FALSE]], $this->uninstalled);
    $this->assertStringContainsString('uninstalled', $message);
    $this->assertSame([RfcLogLevel::NOTICE], array_column($this->logger->records, 'level'));
  }

  /**
   * With its code gone and no view using it, the module is forgotten.
   *
   * The module installer cannot uninstall a module without code: the module
   * leaves core.extension and system.schema, its settings and its sample view
   * are deleted, the other views are kept.
   */
  public function testUnusedModuleWithoutCodeIsForgotten(): void {
    $this->installViewsJsonSource();

    $message = $this->update(FALSE);

    $this->assertSame([], $this->uninstalled);
    $modules = $this->config('core.extension')->get('module');
    $this->assertArrayNotHasKey(ViewsJsonSourceRemover::MODULE, $modules);
    $this->assertArrayHasKey('system', $modules);
    $this->assertArrayHasKey('user', $modules);
    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has(ViewsJsonSourceRemover::MODULE));
    $this->assertTrue($this->config(ViewsJsonSourceRemover::SETTINGS)->isNew());
    $this->assertTrue($this->config(ViewsJsonSourceRemover::SAMPLE_VIEW)->isNew());
    $this->assertFalse($this->config('views.view.content')->isNew());
    $this->assertStringContainsString('core.extension', $message);
    $this->assertSame([RfcLogLevel::NOTICE], array_column($this->logger->records, 'level'));
    $this->assertSame('views_json_source is not installed: nothing to do.', $this->update(FALSE));
  }

  /**
   * A view that depends on the module keeps it, with or without its code.
   */
  public function testModuleUsedBySiteViewIsKept(): void {
    foreach ([TRUE, FALSE] as $has_code) {
      $this->installViewsJsonSource();
      $this->writeView('agences', TRUE, ['views_json_source'], 'json');

      $message = $this->update($has_code);

      $this->assertSame([], $this->uninstalled);
      $this->assertStillListed();
      $this->assertFalse($this->config('views.view.agences')->isNew());
      $this->assertStringContainsString('agences', $message);
      $this->assertStringContainsString('composer.json', $message);
      $this->assertSame(!$has_code, str_contains($message, 'missing'));
      $this->assertSame(RfcLogLevel::WARNING, end($this->logger->records)['level']);
    }
  }

  /**
   * A view on the base table of the module, without the dependency, counts.
   */
  public function testViewOnTheJsonBaseTableKeepsTheModule(): void {
    $this->installViewsJsonSource();
    $this->writeView('flux', TRUE, [], 'json');

    $message = $this->update(FALSE);

    $this->assertStillListed();
    $this->assertStringContainsString('flux', $message);
  }

  /**
   * The sample view of the module, once enabled by the site, counts.
   */
  public function testEnabledSampleViewKeepsTheModule(): void {
    $this->installViewsJsonSource();
    $this->writeView('views_json_source', TRUE, ['views_json_source'], 'json');

    $message = $this->update(TRUE);

    $this->assertSame([], $this->uninstalled);
    $this->assertStillListed();
    $this->assertStringContainsString('views_json_source kept', $message);
  }

  /**
   * A module listed only by its schema version is handled too.
   */
  public function testModuleListedOnlyInSystemSchema(): void {
    $this->container->get('keyvalue')->get('system.schema')->set(ViewsJsonSourceRemover::MODULE, 8000);

    $this->update(FALSE);

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has(ViewsJsonSourceRemover::MODULE));
  }

  /**
   * When the module installer refuses, the module is kept and the update ends.
   */
  public function testRefusedUninstallKeepsTheModule(): void {
    $this->installViewsJsonSource();

    $refused = $this->update(TRUE, NULL, FALSE);
    $invalid = $this->update(TRUE, new ModuleUninstallValidatorException('Fields pending deletion'));

    $this->assertStillListed();
    $this->assertStringContainsString('other installed modules depend on it', $refused);
    $this->assertStringContainsString('Fields pending deletion', $invalid);
    $this->assertCount(2, $this->uninstalled);
    $this->assertSame([RfcLogLevel::WARNING, RfcLogLevel::WARNING], array_column($this->logger->records, 'level'));
  }

  /**
   * Update 10006 with the real services of the container, without stubs.
   *
   * The path depends on the codebase, as on a project: where the code of
   * views_json_source is there (a project that requires the package, or a
   * codebase built before this version), the module is installed with the
   * real module installer, then uninstalled by the update; where it is gone
   * (the CI of the profile, which no longer requires the package), the site
   * lists it without its code and the update removes it from the stored data.
   */
  public function testRealServices(): void {
    $has_code = $this->container->get('extension.list.module')->exists(ViewsJsonSourceRemover::MODULE);
    if ($has_code) {
      // The uninstall of a module clears its user data.
      $this->installSchema('user', ['users_data']);
      $this->container->get('module_installer')->install([ViewsJsonSourceRemover::MODULE]);
      $this->assertTrue($this->container->get('module_handler')->moduleExists(ViewsJsonSourceRemover::MODULE));
    }
    else {
      $this->installViewsJsonSource();
    }

    $message = (string) vactory_core_update_10006();

    $this->assertStringContainsString($has_code ? 'uninstalled' : 'removed from core.extension', $message);
    $this->assertArrayNotHasKey(ViewsJsonSourceRemover::MODULE, $this->config('core.extension')->get('module'));
    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has(ViewsJsonSourceRemover::MODULE));
    $this->assertTrue($this->config(ViewsJsonSourceRemover::SETTINGS)->isNew());
    $this->assertTrue($this->config(ViewsJsonSourceRemover::SAMPLE_VIEW)->isNew());
    $this->assertStringContainsString('nothing to do', (string) vactory_core_update_10006());
  }

}
