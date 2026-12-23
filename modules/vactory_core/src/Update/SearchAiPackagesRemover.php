<?php

namespace Drupal\vactory_core\Update;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Removes the modules of drupal/openai and voidagency/search_api_ai.
 *
 * Only vactory_decoupled_search_ai, removed from the profile (Redmine #71102,
 * see RemovedModulesCleaner), used these packages. The profile no longer
 * requires them, so their code leaves the project with the profile (composer
 * install runs before drush updb), unless the project requires them itself.
 *
 * A listed module of these packages whose code is still there is kept: the
 * project requires the package itself. A listed module whose code is gone
 * cannot be uninstalled by the module installer: it is removed from the stored
 * data, as RemovedModulesCleaner does (core.extension, installed schema
 * version, config named after the module). Otherwise the next update that
 * installs a module fails ("The module ... does not exist").
 *
 * A Search API server on the Pinecone backend of search_api_pinecone is
 * deleted with that module, and its indexes are disabled and detached from it,
 * as Search API does when a server is removed.
 *
 * Nothing is done on a site that lists none of these modules.
 *
 * @internal
 */
final class SearchAiPackagesRemover {

  /**
   * Modules of drupal/openai (1.0.0-beta4) and voidagency/search_api_ai.
   *
   * Submodules first, so that the report lists them before their parent.
   */
  public const MODULES = [
    'openai_audio',
    'openai_chatgpt',
    'openai_ckeditor',
    'openai_content',
    'openai_dalle',
    'openai_dblog',
    'openai_devel',
    'openai_eca',
    'openai_embeddings',
    'openai_prompt',
    'openai_tts',
    'search_api_ai_explorer',
    'search_api_pinecone',
    'search_api_ai',
    'openai',
  ];

  /**
   * Search API backend plugin of search_api_pinecone.
   */
  public const PINECONE_BACKEND = 'search_api_pinecone';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly ModuleExtensionList $moduleList,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Creates the remover from the container.
   */
  public static function create(): self {
    return new self(
      \Drupal::configFactory(),
      \Drupal::service('keyvalue'),
      \Drupal::service('extension.list.module'),
      \Drupal::logger('vactory_core'),
    );
  }

  /**
   * Returns the modules of the packages that the site lists.
   *
   * A module counts when it is in core.extension or has an installed schema
   * version.
   *
   * @return string[]
   *   Machine names.
   */
  public function listedModules(): array {
    $enabled = (array) $this->configFactory->get('core.extension')->get('module');
    $schema = $this->keyValueFactory->get('system.schema');
    return array_values(array_filter(self::MODULES, static fn (string $module) => array_key_exists($module, $enabled) || $schema->has($module)));
  }

  /**
   * Removes the listed modules whose code is gone.
   *
   * @return string
   *   What was done (or why nothing was done).
   */
  public function remove(): string {
    $listed = $this->listedModules();
    if (!$listed) {
      return 'No module of drupal/openai or voidagency/search_api_ai is installed: nothing to do.';
    }
    $kept = array_values(array_filter($listed, fn (string $module) => $this->moduleList->exists($module)));
    $gone = array_values(array_diff($listed, $kept));
    $report = [];
    if ($kept) {
      $report[] = sprintf('Kept, their code is there (the project requires the package itself): %s.', implode(', ', $kept));
    }
    if ($gone) {
      $report = array_merge($report, $this->detachPineconeServers($gone), $this->forget($gone));
    }
    $message = implode(' ', $report);
    $this->logger->notice('Modules of drupal/openai and voidagency/search_api_ai, no longer required by the profile: @report', ['@report' => $message]);
    return $message;
  }

  /**
   * Deletes the Pinecone servers and detaches their indexes.
   *
   * @param string[] $gone
   *   Modules whose code is gone.
   *
   * @return string[]
   *   One line per server deleted.
   */
  private function detachPineconeServers(array $gone): array {
    if (!in_array('search_api_pinecone', $gone, TRUE)) {
      return [];
    }
    $report = [];
    foreach ($this->configFactory->listAll('search_api.server.') as $name) {
      $server = $this->configFactory->getEditable($name);
      if ($server->get('backend') !== self::PINECONE_BACKEND) {
        continue;
      }
      $id = (string) $server->get('id');
      $indexes = [];
      foreach ($this->configFactory->listAll('search_api.index.') as $index_name) {
        $index = $this->configFactory->getEditable($index_name);
        if ($index->get('server') !== $id) {
          continue;
        }
        $config_dependencies = array_values(array_diff((array) $index->get('dependencies.config'), [$name]));
        $index->set('server', NULL)->set('status', FALSE)->set('dependencies.config', $config_dependencies)->save();
        $indexes[] = (string) $index->get('id');
      }
      $server->delete();
      $report[] = sprintf('Search API server %s (Pinecone backend) deleted%s.', $id, $indexes ? '; index(es) disabled and detached from it: ' . implode(', ', $indexes) : '');
    }
    return $report;
  }

  /**
   * Removes the modules from the stored data (their code is gone).
   *
   * @param string[] $modules
   *   Machine names.
   *
   * @return string[]
   *   One line.
   */
  private function forget(array $modules): array {
    $deleted = [];
    foreach ($modules as $module) {
      foreach ($this->configFactory->listAll($module . '.') as $name) {
        $this->configFactory->getEditable($name)->delete();
        $deleted[] = $name;
      }
    }
    $extension = $this->configFactory->getEditable('core.extension');
    $list = (array) $extension->get('module');
    $schema = $this->keyValueFactory->get('system.schema');
    foreach ($modules as $module) {
      unset($list[$module]);
      $schema->delete($module);
    }
    $extension->set('module', $list)->save();
    return [sprintf('Code gone, removed from core.extension and system.schema: %s. Config deleted: %s.', implode(', ', $modules), $deleted ? implode(', ', $deleted) : 'none')];
  }

}
