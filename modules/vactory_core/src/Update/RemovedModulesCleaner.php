<?php

namespace Drupal\vactory_core\Update;

use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Cleans a site of the modules removed from the profile.
 *
 * The modules vactory_redirect, vactory_seo_noindex and
 * vactory_wysiwyg_301to200 left the profile (Redmine #71340, #71341, #71342),
 * and so did vactory_decoupled_search_ai, whose search could not work anymore
 * (Redmine #71102). A site that still lists one of them in core.extension,
 * with its code gone, fails the updates that install a module ("The module
 * ... does not exist").
 * The module installer cannot uninstall a module whose code is missing, so the
 * cleanup is done here on the stored data: core.extension, the installed schema
 * versions, the settings, the view and the text format filter of the removed
 * modules, and the permissions they declared.
 *
 * The list of paths of vactory_seo_noindex is never lost silently: when it is
 * not empty, it is written to the log and its settings are kept.
 *
 * The contrib module views_json_source, which vactory_wysiwyg_301to200 needed,
 * is not touched: its package stays in the profile until the sites that enabled
 * it are surveyed, and a site may use it in a view of its own.
 *
 * The contrib modules that vactory_decoupled_search_ai needed (packages
 * drupal/openai and voidagency/search_api_ai, no longer required by the
 * profile) are not touched here: SearchAiPackagesRemover handles them.
 *
 * Nothing is done on a site that lists none of the removed modules.
 *
 * @internal
 */
final class RemovedModulesCleaner {

  /**
   * Modules removed from the profile.
   */
  public const MODULES = [
    'vactory_redirect',
    'vactory_seo_noindex',
    'vactory_wysiwyg_301to200',
    'vactory_decoupled_search_ai',
  ];

  /**
   * Permissions declared (or used) by the removed modules.
   */
  public const PERMISSIONS = [
    'administer vactory_seo_noindex configuration',
    'view wysiwyg 301 redirects log',
  ];

  /**
   * Plugin id of the text format filter of vactory_wysiwyg_301to200.
   */
  public const FILTER = 'vactory_wysiwyg_301to200';

  /**
   * Settings of the removed modules, deleted with them.
   */
  public const SETTINGS = [
    'vactory_redirect.settings',
    'vactory_seo_noindex.settings',
  ];

  /**
   * View shipped by vactory_wysiwyg_301to200.
   */
  public const VIEW = 'views.view.wysiwyg_301to200';

  /**
   * Settings of vactory_seo_noindex, which hold the list of paths.
   */
  private const NOINDEX_SETTINGS = 'vactory_seo_noindex.settings';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * Creates the cleaner from the container.
   */
  public static function create(): self {
    return new self(
      \Drupal::configFactory(),
      \Drupal::service('keyvalue'),
      \Drupal::logger('vactory_core'),
    );
  }

  /**
   * Returns the removed modules that the site still lists.
   *
   * A module counts when it is in core.extension or has an installed schema
   * version.
   *
   * @return string[]
   *   Machine names.
   */
  public function listedModules(): array {
    $enabled = array_keys((array) $this->configFactory->get('core.extension')->get('module'));
    $schema = $this->keyValueFactory->get('system.schema');
    return array_values(array_filter(self::MODULES, static fn (string $module) => in_array($module, $enabled, TRUE) || $schema->has($module)));
  }

  /**
   * Cleans the site; does nothing when no removed module is listed.
   *
   * @return string[]
   *   What was done, one line per action (empty when nothing was listed).
   */
  public function clean(): array {
    $modules = $this->listedModules();
    if (!$modules) {
      return [];
    }
    $report = [];
    $paths = in_array('vactory_seo_noindex', $modules, TRUE) ? $this->noindexPaths() : [];
    if ($paths) {
      $this->logger->warning('vactory_seo_noindex is removed from the profile. Its list of @count path(s) to exclude from indexing is kept in the configuration vactory_seo_noindex.settings (artifact_json), and is not applied anymore. Set the Robots tag to noindex (Metatag, Advanced tab) on each of these pages, then delete the settings with "drush config:delete vactory_seo_noindex.settings". Paths: @paths', [
        '@count' => count($paths),
        '@paths' => implode(', ', $paths),
      ]);
      $report[] = sprintf('vactory_seo_noindex: %d path(s) to exclude from indexing written to the log (channel vactory_core), settings kept.', count($paths));
    }
    $report = array_merge(
      $report,
      $this->removeFilter(),
      $this->removePermissions(),
      $this->deleteConfigs(array_diff(array_merge(self::SETTINGS, [self::VIEW]), $paths ? [self::NOINDEX_SETTINGS] : [])),
      $this->forgetModules($modules),
    );
    $this->logger->notice('Modules removed from the profile and cleaned from the site: @modules. @report', [
      '@modules' => implode(', ', $modules),
      '@report' => implode(' ', $report),
    ]);
    return $report;
  }

  /**
   * Returns the paths stored by vactory_seo_noindex (empty when none).
   *
   * @return string[]
   *   Paths; a value that is not a JSON list is returned as it is, so that it
   *   is not lost either.
   */
  private function noindexPaths(): array {
    $raw = trim((string) $this->configFactory->get(self::NOINDEX_SETTINGS)->get('artifact_json'));
    if ($raw === '' || $raw === '[]') {
      return [];
    }
    $decoded = json_decode($raw, TRUE);
    if (!is_array($decoded)) {
      return [$raw];
    }
    return array_values(array_filter(array_map('strval', array_filter($decoded, 'is_scalar')), static fn (string $path) => trim($path) !== ''));
  }

  /**
   * Removes the filter of vactory_wysiwyg_301to200 from the text formats.
   *
   * @return string[]
   *   One line when formats were changed.
   */
  private function removeFilter(): array {
    $formats = [];
    foreach ($this->configFactory->listAll('filter.format.') as $name) {
      $config = $this->configFactory->getEditable($name);
      if ($config->get('filters.' . self::FILTER) === NULL) {
        continue;
      }
      $config->clear('filters.' . self::FILTER);
      $this->dropModuleDependencies($config);
      $config->save();
      $formats[] = substr($name, strlen('filter.format.'));
    }
    return $formats ? [sprintf('Filter %s removed from the text format(s): %s.', self::FILTER, implode(', ', $formats))] : [];
  }

  /**
   * Removes the permissions of the removed modules from the roles.
   *
   * @return string[]
   *   One line when roles were changed.
   */
  private function removePermissions(): array {
    $roles = [];
    foreach ($this->configFactory->listAll('user.role.') as $name) {
      $config = $this->configFactory->getEditable($name);
      $permissions = (array) $config->get('permissions');
      $kept = array_values(array_diff($permissions, self::PERMISSIONS));
      $listed = array_intersect((array) $config->get('dependencies.module'), self::MODULES);
      if ($kept === $permissions && !$listed) {
        continue;
      }
      $config->set('permissions', $kept);
      $this->dropModuleDependencies($config);
      $config->save();
      $roles[] = substr($name, strlen('user.role.'));
    }
    return $roles ? [sprintf('Permissions of the removed modules revoked from the role(s): %s.', implode(', ', $roles))] : [];
  }

  /**
   * Deletes the stored configs that exist.
   *
   * @param string[] $names
   *   Config names.
   *
   * @return string[]
   *   One line when configs were deleted.
   */
  private function deleteConfigs(array $names): array {
    $deleted = [];
    foreach ($names as $name) {
      $config = $this->configFactory->getEditable($name);
      if (!$config->isNew()) {
        $config->delete();
        $deleted[] = $name;
      }
    }
    return $deleted ? [sprintf('Config deleted: %s.', implode(', ', $deleted))] : [];
  }

  /**
   * Removes the modules from core.extension and from the installed schemas.
   *
   * @param string[] $modules
   *   Machine names.
   *
   * @return string[]
   *   One line.
   */
  private function forgetModules(array $modules): array {
    $extension = $this->configFactory->getEditable('core.extension');
    $list = (array) $extension->get('module');
    $schema = $this->keyValueFactory->get('system.schema');
    foreach ($modules as $module) {
      unset($list[$module]);
      $schema->delete($module);
    }
    $extension->set('module', $list)->save();
    return [sprintf('Removed from core.extension and system.schema: %s.', implode(', ', $modules))];
  }

  /**
   * Removes the removed modules from the dependencies of a config.
   *
   * @param \Drupal\Core\Config\Config $config
   *   Editable config; the caller saves it.
   */
  private function dropModuleDependencies(Config $config): void {
    $dependencies = $config->get('dependencies.module');
    if (is_array($dependencies)) {
      $config->set('dependencies.module', array_values(array_diff($dependencies, self::MODULES)));
    }
  }

}
