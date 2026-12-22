<?php

namespace Drupal\vactory_core\Update;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Extension\ModuleUninstallValidatorException;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Psr\Log\LoggerInterface;

/**
 * Uninstalls views_json_source, no longer required by the profile.
 *
 * Only a module removed from the profile (Redmine #71342, see
 * RemovedModulesCleaner) used the contrib module views_json_source. The
 * profile no longer requires its package drupal/views_json_source (Redmine
 * #72991).
 *
 * A site that lists the module is left as it is when one of its views uses it
 * (dependency on the module, or the base table "json" of the module): the
 * project must then require the package in its own composer.json. The sample
 * view shipped by the module (views.view.views_json_source) does not count
 * while it is disabled, as it is installed.
 *
 * Otherwise the module is uninstalled. When the code of the module is already
 * gone (composer install runs before drush updb, and the package left with the
 * profile), the module installer cannot uninstall it: the module is removed
 * from the stored data, as RemovedModulesCleaner does for the modules removed
 * from the profile (core.extension, installed schema version, its settings and
 * its disabled sample view).
 *
 * @internal
 */
final class ViewsJsonSourceRemover {

  /**
   * The contrib module.
   */
  public const MODULE = 'views_json_source';

  /**
   * Sample view shipped (disabled) by the module in config/optional.
   */
  public const SAMPLE_VIEW = 'views.view.views_json_source';

  /**
   * Base table of the views built on the module.
   */
  public const BASE_TABLE = 'json';

  /**
   * Settings of the module.
   */
  public const SETTINGS = 'views_json_source.settings';

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly KeyValueFactoryInterface $keyValueFactory,
    private readonly ModuleExtensionList $moduleList,
    private readonly ModuleInstallerInterface $moduleInstaller,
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
      \Drupal::service('module_installer'),
      \Drupal::logger('vactory_core'),
    );
  }

  /**
   * Whether the site lists the module (core.extension or installed schema).
   */
  public function isListed(): bool {
    $enabled = (array) $this->configFactory->get('core.extension')->get('module');
    return array_key_exists(self::MODULE, $enabled) || $this->keyValueFactory->get('system.schema')->has(self::MODULE);
  }

  /**
   * Returns the views of the site that use the module.
   *
   * @return string[]
   *   View ids.
   */
  public function dependentViews(): array {
    $views = [];
    foreach ($this->configFactory->listAll('views.view.') as $name) {
      $data = $this->configFactory->get($name)->getRawData();
      if ($name === self::SAMPLE_VIEW && empty($data['status'])) {
        continue;
      }
      if (in_array(self::MODULE, (array) ($data['dependencies']['module'] ?? []), TRUE)
        || ($data['base_table'] ?? NULL) === self::BASE_TABLE) {
        $views[] = substr($name, strlen('views.view.'));
      }
    }
    return $views;
  }

  /**
   * Uninstalls the module when no view uses it.
   *
   * @return string
   *   What was done (or why nothing was done).
   */
  public function remove(): string {
    if (!$this->isListed()) {
      return 'views_json_source is not installed: nothing to do.';
    }
    $views = $this->dependentViews();
    if ($views) {
      $message = sprintf('views_json_source kept: used by the view(s) %s. The profile no longer requires drupal/views_json_source: require it in the composer.json of the project.', implode(', ', $views));
      if (!$this->moduleList->exists(self::MODULE)) {
        $message .= ' Its code is missing: the site reports it as a missing module until the package is required.';
      }
      $this->logger->warning($message);
      return $message;
    }
    if (!$this->moduleList->exists(self::MODULE)) {
      $message = $this->forget();
      $this->logger->notice($message);
      return $message;
    }
    $refused = $this->uninstall();
    if ($refused !== NULL) {
      $this->logger->warning($refused);
      return $refused;
    }
    $message = 'views_json_source uninstalled: no view uses it.';
    $this->logger->notice($message);
    return $message;
  }

  /**
   * Uninstalls the module with the module installer (its code is there).
   *
   * @return string|null
   *   Why the module was kept, or NULL when it was uninstalled.
   */
  private function uninstall(): ?string {
    try {
      if (!$this->moduleInstaller->uninstall([self::MODULE], FALSE)) {
        return 'views_json_source kept: other installed modules depend on it. The profile no longer requires drupal/views_json_source: require it in the composer.json of the project.';
      }
    }
    catch (ModuleUninstallValidatorException $e) {
      return sprintf('views_json_source kept: it cannot be uninstalled (%s). The profile no longer requires drupal/views_json_source: require it in the composer.json of the project, or uninstall it by hand.', $e->getMessage());
    }
    return NULL;
  }

  /**
   * Removes the module from the stored data (its code is gone).
   *
   * @return string
   *   What was done.
   */
  private function forget(): string {
    $deleted = [];
    foreach ([self::SETTINGS, self::SAMPLE_VIEW] as $name) {
      $config = $this->configFactory->getEditable($name);
      if (!$config->isNew()) {
        $config->delete();
        $deleted[] = $name;
      }
    }
    $extension = $this->configFactory->getEditable('core.extension');
    $modules = (array) $extension->get('module');
    unset($modules[self::MODULE]);
    $extension->set('module', $modules)->save();
    $this->keyValueFactory->get('system.schema')->delete(self::MODULE);
    return sprintf('views_json_source, whose code is gone, removed from core.extension and system.schema (no view uses it). Config deleted: %s.', $deleted ? implode(', ', $deleted) : 'none');
  }

}
