<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_core\Update\SearchAiPackagesRemover;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Update 10007 of vactory_core removes the modules of the dropped packages.
 *
 * The profile no longer requires drupal/openai and voidagency/search_api_ai
 * (Redmine #71102). The state of a site is written as the module installer
 * stored it (core.extension, system.schema, settings, Search API server and
 * index), then the update function runs, as drush updb does.
 *
 * Whether the code of a module is there depends on the project (the packages
 * left with the profile, unless the project requires them): only the module
 * list service is replaced by a stub, so that both cases run the same way here
 * and in the CI, where the packages are no longer installed.
 *
 * The config of these contrib modules and of Search API has no schema here
 * (their code is not installed): it is written to the config storage, and the
 * index that the update saves is excluded from the schema checker.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class SearchAiPackagesRemoverTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * Search API is not installed here: its index has no schema.
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['search_api.index.ai_content', 'search_api.index.content'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/vactory_core.install';
  }

  /**
   * Writes the state of a site that enabled the search AI modules.
   *
   * The site has a Pinecone server with an index on it, and a database server
   * with another index.
   *
   * @param string[] $modules
   *   Modules of the packages to list.
   */
  private function listModules(array $modules): void {
    $extension = $this->config('core.extension');
    $list = $extension->get('module');
    foreach ($modules as $module) {
      $list[$module] = 0;
      $this->container->get('keyvalue')->get('system.schema')->set($module, 8000);
    }
    $extension->set('module', $list)->save();
    $storage = $this->container->get('config.storage');
    $storage->write('openai.settings', ['model' => 'gpt-3.5-turbo']);
    $storage->write('openai_embeddings.settings', ['model' => 'text-embedding-ada-002']);
    $storage->write('search_api.server.pinecone', [
      'id' => 'pinecone',
      'backend' => SearchAiPackagesRemover::PINECONE_BACKEND,
      'dependencies' => ['module' => ['search_api_pinecone']],
    ]);
    $storage->write('search_api.server.database', ['id' => 'database', 'backend' => 'search_api_db']);
    $storage->write('search_api.index.ai_content', [
      'id' => 'ai_content',
      'status' => TRUE,
      'server' => 'pinecone',
      'dependencies' => ['config' => ['search_api.server.pinecone']],
    ]);
    $storage->write('search_api.index.content', [
      'id' => 'content',
      'status' => TRUE,
      'server' => 'database',
      'dependencies' => ['config' => ['search_api.server.database']],
    ]);
  }

  /**
   * Replaces the module list: the code of the given modules is there.
   *
   * @param string[] $present
   *   Modules whose code is there.
   */
  private function codeOf(array $present): void {
    $list = $this->createMock(ModuleExtensionList::class);
    $list->method('exists')->willReturnCallback(static fn (string $module) => in_array($module, $present, TRUE));
    $this->container->set('extension.list.module', $list);
  }

  /**
   * A site that lists none of the modules is left as it is.
   */
  public function testNothingListedDoesNothing(): void {
    $this->container->get('config.storage')->write('openai.settings', ['model' => 'gpt-3.5-turbo']);
    $before = $this->config('core.extension')->get('module');

    $message = (string) vactory_core_update_10007();

    $this->assertStringContainsString('nothing to do', $message);
    $this->assertSame($before, $this->config('core.extension')->get('module'));
    $this->assertFalse($this->config('openai.settings')->isNew());
  }

  /**
   * Modules whose code is gone are removed, with their config and server.
   */
  public function testModulesWithoutCodeAreForgotten(): void {
    $modules = ['openai', 'openai_embeddings', 'search_api_ai', 'search_api_pinecone'];
    $this->listModules($modules);
    $this->codeOf([]);

    $message = (string) vactory_core_update_10007();

    $left = $this->config('core.extension')->get('module');
    $schema = $this->container->get('keyvalue')->get('system.schema');
    foreach ($modules as $module) {
      $this->assertArrayNotHasKey($module, $left, $module);
      $this->assertFalse($schema->has($module), $module);
    }
    $this->assertArrayHasKey('system', $left);
    $this->assertArrayHasKey('user', $left);
    $this->assertTrue($this->config('openai.settings')->isNew());
    $this->assertTrue($this->config('openai_embeddings.settings')->isNew());
    $this->assertTrue($this->config('search_api.server.pinecone')->isNew());
    $index = $this->config('search_api.index.ai_content');
    $this->assertNull($index->get('server'));
    $this->assertFalse($index->get('status'));
    $this->assertSame([], $index->get('dependencies.config'));
    $this->assertFalse($this->config('search_api.server.database')->isNew());
    $this->assertSame('database', $this->config('search_api.index.content')->get('server'));
    $this->assertTrue($this->config('search_api.index.content')->get('status'));
    $this->assertStringContainsString('removed from core.extension', $message);
    $this->assertStringContainsString('ai_content', $message);

    $this->assertStringContainsString('nothing to do', (string) vactory_core_update_10007());
  }

  /**
   * Modules whose code is there are kept: the project requires the package.
   */
  public function testModulesWithCodeAreKept(): void {
    $this->listModules(['openai', 'openai_ckeditor', 'openai_embeddings']);
    $this->codeOf(['openai', 'openai_ckeditor']);

    $message = (string) vactory_core_update_10007();

    $left = $this->config('core.extension')->get('module');
    $this->assertArrayHasKey('openai', $left);
    $this->assertArrayHasKey('openai_ckeditor', $left);
    $this->assertFalse($this->config('openai.settings')->isNew());
    $this->assertArrayNotHasKey('openai_embeddings', $left);
    $this->assertTrue($this->config('openai_embeddings.settings')->isNew());
    $this->assertFalse($this->config('search_api.server.pinecone')->isNew());
    $this->assertStringContainsString('Kept', $message);
  }

  /**
   * A site that ran update 10004 before #71102 still lists the search module.
   *
   * Update 10004 cleaned vactory_redirect, vactory_seo_noindex and
   * vactory_wysiwyg_301to200 on the sites that ran 3.x before
   * vactory_decoupled_search_ai joined its list: it does not run again there,
   * so update 10007 removes vactory_decoupled_search_ai too.
   */
  public function testSearchModuleLeftByAnEarlierUpdate10004(): void {
    $this->listModules(['vactory_decoupled_search_ai', 'openai', 'search_api_ai']);
    $this->codeOf([]);

    vactory_core_update_10007();

    $left = $this->config('core.extension')->get('module');
    $schema = $this->container->get('keyvalue')->get('system.schema');
    foreach (['vactory_decoupled_search_ai', 'openai', 'search_api_ai'] as $module) {
      $this->assertArrayNotHasKey($module, $left, $module);
      $this->assertFalse($schema->has($module), $module);
    }
    $this->assertStringContainsString('nothing to do', (string) vactory_core_update_10007());
  }

  /**
   * A site in 3.4.1 runs update 10004, then 10007: everything is removed.
   */
  public function testSiteIn341RunsBothUpdates(): void {
    $this->listModules(['vactory_decoupled_search_ai', 'openai', 'search_api_pinecone']);
    $this->codeOf([]);

    $first = (string) vactory_core_update_10004();
    $second = (string) vactory_core_update_10007();

    $left = $this->config('core.extension')->get('module');
    foreach (['vactory_decoupled_search_ai', 'openai', 'search_api_pinecone'] as $module) {
      $this->assertArrayNotHasKey($module, $left, $module);
    }
    $this->assertStringContainsString('vactory_decoupled_search_ai', $first);
    $this->assertStringNotContainsString('vactory_decoupled_search_ai', $second);
    $this->assertTrue($this->config('search_api.server.pinecone')->isNew());
  }

  /**
   * A module listed only by its schema version is removed too.
   */
  public function testModuleListedOnlyInSystemSchema(): void {
    $this->container->get('keyvalue')->get('system.schema')->set('search_api_ai', 8000);
    $this->codeOf([]);

    vactory_core_update_10007();

    $this->assertFalse($this->container->get('keyvalue')->get('system.schema')->has('search_api_ai'));
  }

}
