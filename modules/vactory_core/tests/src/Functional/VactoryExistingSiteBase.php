<?php

namespace Drupal\Tests\vactory_core\Functional;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Config\StorageInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Extension\ModuleInstallerInterface;
use Drupal\Core\Serialization\Yaml;
use Drupal\file\Entity\File;
use Drupal\media\Entity\Media;
use Drupal\media\OEmbed\ProviderRepositoryInterface;
use Drupal\media\OEmbed\ResourceFetcherInterface;
use Drupal\media\OEmbed\UrlResolver;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\vactory_core\Functional\OEmbed\FixtureProviderRepository;
use Drupal\Tests\vactory_core\Functional\OEmbed\FixtureResourceFetcher;
use Drupal\Tests\vactory_core\Functional\OEmbed\OEmbedNetworkGuard;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Base class for Vactory functional tests.
 */
abstract class VactoryExistingSiteBase extends ExistingSiteBase {

  /**
   * List of modules to be installed for the test.
   *
   * @var string[]
   */
  protected array $modulesToInstall = [];

  /**
   * Modules installed for the running test class.
   *
   * Installed once, by the first test of the class that needs them, and
   * uninstalled by the first test of the next class: installing and
   * uninstalling them around every test took about a minute per test
   * (Redmine #72267). Not in tearDownAfterClass(): the request is gone by
   * then and config event subscribers (jsonapi_extras) fail. The modules of
   * the last class of a run stay installed.
   *
   * @var string[]
   */
  private static array $classModules = [];

  /**
   * Test class that installed self::$classModules.
   *
   * @var string|null
   */
  private static ?string $classModulesOwner = NULL;

  /**
   * Config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Language manager.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * Configs to be restored.
   *
   * @var array
   */
  private $cleanUpConfigs = [];

  /**
   * Track created DF files for cleanup.
   *
   * @var array
   */
  protected $createdDfFiles = [];

  /**
   * Track created webforms for cleanup.
   *
   * @var array
   */
  protected $cleanupWebforms = [];

  /**
   * Track created vocabularies for cleanup.
   *
   * @var array
   */
  protected $cleanupVocabularies = [];

  /**
   * Track created file entities for cleanup.
   *
   * @var array
   */
  protected $cleanupFileEntities = [];

  /**
   * Track created media entities for cleanup.
   *
   * @var array
   */
  protected $cleanupMediaEntities = [];

  /**
   * OEmbed services replaced by doubles in the test process.
   */
  private const OEMBED_SERVICES = [
    'media.oembed.provider_repository',
    'media.oembed.resource_fetcher',
    'media.oembed.url_resolver',
  ];

  /**
   * Container whose oEmbed services are replaced.
   *
   * @var object|null
   */
  private ?object $oembedContainer = NULL;

  /**
   * The site's oEmbed services, keyed by service ID.
   *
   * @var object[]
   */
  private array $oembedOriginals = [];

  /**
   * Provider repository and resource fetcher in use, empty before setUp().
   *
   * @var object[]
   */
  private array $oembedDoubles = [];

  /**
   * {@inheritDoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Uninstall the modules of the previous class before this class starts;
    // the uninstall rebuilds the container.
    if (self::$classModulesOwner !== static::class) {
      self::uninstallClassModules($this->container->get('module_installer'));
      self::$classModulesOwner = static::class;
      $this->container = \Drupal::getContainer();
    }
    $this->configFactory = $this->container->get('config.factory');
    $this->languageManager = $this->container->get('language_manager');
    $this->prepareRequiredModules();
    // No oEmbed call to the network unless the test mocks it (#72336).
    $guard = new OEmbedNetworkGuard();
    $this->replaceOembedServices($guard, $guard);
  }

  /**
   * Serves oEmbed from fixtures in the test process, without the network.
   *
   * Call it before creating a remote_video media: saving the media reads the
   * provider list (oembed.com) and the resource (YouTube). Every YouTube URL
   * gets the resource of tests/fixtures/oembed/youtube-video.json, without a
   * thumbnail: the media gets the default oEmbed thumbnail. Requests to the
   * site (drupalGet) are not covered: they run in the site process.
   */
  protected function mockOembed(): void {
    $dir = dirname(__DIR__, 2) . '/fixtures/oembed';
    $providers = new FixtureProviderRepository($dir . '/providers.json');
    $fetcher = new FixtureResourceFetcher(
      $providers,
      $dir . '/youtube-video.json'
    );
    $this->replaceOembedServices($providers, $fetcher);
  }

  /**
   * Replaces the oEmbed services of the test process until tearDown().
   *
   * The services of the site are kept and put back by
   * restoreOembedServices(). Never set a service to NULL: the next container
   * rebuild (a module install) fails on it, in this test or a later one.
   *
   * @param \Drupal\media\OEmbed\ProviderRepositoryInterface $providers
   *   The provider repository.
   * @param \Drupal\media\OEmbed\ResourceFetcherInterface $fetcher
   *   The resource fetcher.
   */
  private function replaceOembedServices(
    ProviderRepositoryInterface $providers,
    ResourceFetcherInterface $fetcher,
  ): void {
    $this->oembedDoubles = [$providers, $fetcher];
    // The container may have been rebuilt by a module install.
    $container = \Drupal::getContainer();
    if ($this->oembedContainer !== $container) {
      $this->oembedContainer = $container;
      $this->oembedOriginals = [];
      foreach (self::OEMBED_SERVICES as $id) {
        $this->oembedOriginals[$id] = $container->get($id);
      }
    }
    $container->set('media.oembed.provider_repository', $providers);
    $container->set('media.oembed.resource_fetcher', $fetcher);
    $container->set('media.oembed.url_resolver', new UrlResolver(
      $providers,
      $fetcher,
      $container->get('http_client'),
      $container->get('module_handler'),
      $container->get('cache.default')
    ));
    // The oEmbed source plugins, held by the media types, keep the services
    // they were built with.
    $container->get('entity_type.manager')->getStorage('media_type')
      ->resetCache();
  }

  /**
   * Puts the doubles back if a module install rebuilt the container.
   */
  private function ensureOembedServices(): void {
    if ($this->oembedDoubles && $this->oembedContainer !== \Drupal::getContainer()) {
      $this->replaceOembedServices(...$this->oembedDoubles);
    }
  }

  /**
   * Gives the site's oEmbed services back to the container.
   *
   * The container outlives the test: the next tests run in the same process.
   */
  private function restoreOembedServices(): void {
    $container = \Drupal::getContainer();
    // A rebuilt container never had the doubles.
    if ($this->oembedContainer === $container) {
      foreach ($this->oembedOriginals as $id => $service) {
        $container->set($id, $service);
      }
      $container->get('entity_type.manager')->getStorage('media_type')
        ->resetCache();
    }
    $this->oembedContainer = NULL;
    $this->oembedOriginals = [];
    $this->oembedDoubles = [];
  }

  /**
   * Fetch node jsonapi.
   */
  protected function fetchNodeJsonApi(EntityInterface $entity, $langcode, $expectedStatusCode = 200, $queryParams = []) {
    $entity_type = $entity->getEntityTypeId();
    $bundle = $entity->bundle();
    $entity_uuid = $entity->uuid();

    $path = $this->buildJsonApiItemPath($entity_type, $bundle, $entity_uuid);

    // Full URL (for request context).
    $fullUrl = "{$this->baseUrl}/{$langcode}{$path}";
    if (!empty($queryParams)) {
      $fullUrl .= '?' . http_build_query($queryParams);
    }

    // Fetch the node via JSON:API.
    $this->drupalGet($fullUrl);
    // Assert response status.
    $this->assertSession()->statusCodeEquals($expectedStatusCode);

    // Decode response.
    return json_decode($this->getSession()->getPage()->getContent(), TRUE);
  }

  /**
   * Builds the full JSON:API path for a specific entity item.
   *
   * @param string $entity_type
   *   The entity type ID (e.g., 'node', 'taxonomy_term').
   * @param string $bundle
   *   The bundle name (e.g., 'vactory_page', 'article').
   * @param string $uuid
   *   The UUID of the entity.
   *
   * @return string
   *   The complete JSON:API path (e.g., '/api/node/vactory_page/uuid-here').
   */
  private function buildJsonApiItemPath(string $entity_type, string $bundle, string $uuid): string {
    $prefix = $this->getJsonApiPrefix();
    $relative = $this->getResourceRelativePath($entity_type, $bundle);
    return $prefix . '/' . $relative . '/' . $uuid;
  }

  /**
   * Gets the relative resource path for a given entity type and bundle.
   *
   * Attempts to retrieve the path from the JSON:API resource type repository.
   * Falls back to the default structure (entity_type/bundle) if unavailable.
   *
   * @param string $entity_type
   *   The entity type ID (e.g., 'node', 'taxonomy_term').
   * @param string $bundle
   *   The bundle name (e.g., 'vactory_page', 'article').
   *
   * @return string
   *   The relative resource path (e.g., 'node/vactory_page').
   */
  private function getResourceRelativePath(string $entity_type, string $bundle): string {
    try {
      $resourceTypeRepository = $this->container->get('jsonapi.resource_type.repository');
      $resource_type = $resourceTypeRepository->get($entity_type, $bundle);
      $path = $resource_type->getPath();
      if (is_string($path) && $path !== '') {
        return trim($path, '/');
      }
    }
    catch (\Throwable $e) {
      // Fallback will be used.
    }
    // Fallback to core default structure.
    return trim($entity_type . '/' . $bundle, '/');
  }

  /**
   * Gets the JSON:API prefix path.
   *
   * Retrieves the configured JSON:API prefix from jsonapi_extras settings,
   * or defaults to 'api' if not configured.
   *
   * @return string
   *   The JSON:API prefix with leading slash (e.g., '/api').
   */
  private function getJsonApiPrefix(): string {
    $prefix = $this->configFactory->get('jsonapi_extras.settings')->get('path_prefix');
    if (!is_string($prefix) || $prefix === '') {
      $prefix = 'api';
    }
    return '/' . ltrim($prefix, '/');
  }

  /**
   * Modifies a configuration value and stores the original for cleanup.
   *
   * This method updates a configuration value and tracks the original value
   * so it can be restored during tearDown().
   *
   * @param string $config_name
   *   The configuration object name (e.g., 'system.site').
   * @param string $key
   *   The configuration key to modify (e.g., 'page.front').
   * @param mixed $value
   *   The new value to set.
   * @param string|null $langcode
   *   (optional) The language code. If NULL, uses default language.
   */
  protected function modifyConfigValue($config_name, $key, $value, $langcode = NULL) {
    $default_langcode = $this->languageManager->getDefaultLanguage()->getId();

    // Normaliser le langcode.
    if (!$langcode) {
      $langcode = $default_langcode;
    }

    if ($langcode !== $default_langcode) {
      // Cas de traductions.
      $config = $this->languageManager->getLanguageConfigOverride($langcode, $config_name);
      $storage_key = $langcode;
    }
    else {
      // Cas de langue par défaut.
      $config = $this->configFactory->getEditable($config_name);
      $storage_key = 'default';
    }
    // Keep the value from before the test: a second change of the same key
    // must not replace it with the first change (Redmine #72187).
    if (!array_key_exists($key, $this->cleanUpConfigs[$storage_key][$config_name] ?? [])) {
      $this->cleanUpConfigs[$storage_key][$config_name][$key] = $config->get($key);
    }

    // Set new value.
    $config->set($key, $value);
    $config->save();
  }

  /**
   * Check if the required module is installed,otherwise we install it.
   */
  private function prepareRequiredModules(): void {
    $moduleHandler = $this->container->get('module_handler');
    $missing_modules = [];
    foreach ($this->modulesToInstall as $module) {
      // Check if the module is already installes, otherwise we install it.
      if (!$moduleHandler->moduleExists($module)) {
        $missing_modules[] = $module;
      }
    }
    // Install modules which are not already installed.
    if (!empty($missing_modules)) {
      $this->installModules($missing_modules);
    }
  }

  /**
   * Installs the given modules and tracks them for cleanup.
   */
  private function installModules(array $modules) {
    $moduleHandler = $this->container->get('module_handler');
    $modules = array_values(array_filter($modules, fn($module) => !$moduleHandler->moduleExists($module)));
    if (empty($modules)) {
      return;
    }
    $before = self::installedModules();
    self::$classModules = [...self::$classModules, ...$modules];
    $moduleInstaller = $this->container->get('module_installer');
    $moduleInstaller->install($modules);
    // Track the dependencies installed with them too: left installed, they
    // change the site for the next classes (rate, votingapi, flag…).
    $added = array_diff(self::installedModules(), $before, $modules);
    $previous = array_diff(self::$classModules, $modules);
    // Dependencies after the requested modules: uninstalled first, with
    // their dependents (see uninstallClassModules()).
    self::$classModules = array_values(array_unique([...$previous, ...$modules, ...$added]));
  }

  /**
   * Names of the installed modules.
   *
   * @return string[]
   *   Module names.
   */
  private static function installedModules(): array {
    // Editable: read from the storage, not from the static cache of the
    // config factory, stale in the test process after an install.
    return array_keys(\Drupal::configFactory()->getEditable('core.extension')->get('module') ?? []);
  }

  /**
   * Creates a volatile dynamic field (DF) configuration file.
   *
   * Installs the required module 'vactory_dynamic_field_volatile',
   * encodes the settings as YAML, writes them to a private directory,
   * and tracks the directory for cleanup.
   *
   * @param array $settings
   *   The dynamic field settings to save.
   * @param string $name
   *   The name of the dynamic field (used for directory and file naming).
   *
   * @return string
   *   A string combining the module name and the DF name, in the format
   *   "module_name:df_name".
   */
  protected function createVolatileDf(array $settings, string $name) {
    $df_creator_module = 'vactory_dynamic_field_volatile';
    $this->installModules([$df_creator_module]);
    $yaml_config = Yaml::encode($settings);
    $dest_uri = 'private://volatile-df';
    $dest_df_uri = $dest_uri . '/' . $name;

    if (!file_exists($dest_df_uri)) {
      mkdir($dest_df_uri, 0777, TRUE);
    }

    $filepath = \Drupal::service('file_system')->realpath($dest_df_uri . '/settings.yml');
    file_put_contents($filepath, $yaml_config);

    // Track the directory for cleanup.
    $this->createdDfFiles[] = \Drupal::service('file_system')->realpath($dest_df_uri);

    return implode(':', [$df_creator_module, $name]);
  }

  /**
   * Recursively removes a directory and all its contents.
   *
   * @param string $dir
   *   The path to the directory to remove.
   */
  protected function removeDirectory(string $dir): void {
    if (!is_dir($dir)) {
      return;
    }

    $files = array_diff(scandir($dir), ['.', '..']);
    foreach ($files as $file) {
      $path = $dir . DIRECTORY_SEPARATOR . $file;
      if (is_dir($path)) {
        $this->removeDirectory($path);
      }
      else {
        unlink($path);
      }
    }
    rmdir($dir);
  }

  /**
   * Creates and saves a new paragraph entity from the given values.
   *
   * This method creates a "paragraph" entity using the provided values,
   * saves it to the database, and adds it to the cleanup list to be
   * deleted later.
   *
   * @param array $values
   *   An associative array of field values for the paragraph.
   *
   * @return \Drupal\paragraphs\Entity\Paragraph
   *   The created and saved paragraph entity.
   */
  protected function createParagraph(array $values) {
    $paragraphStorage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $paragraph = $paragraphStorage->create($values);
    $paragraph->save();
    $this->cleanupEntities[] = $paragraph;
    return $paragraph;
  }

  /**
   * Creates a webform entity.
   *
   * @param array $values
   *   An array of values to set, keyed by property name.
   *
   * @return \Drupal\webform\Entity\Webform
   *   The created webform entity.
   */
  protected function createWebform(array $values) {
    $storage = \Drupal::entityTypeManager()->getStorage('webform');
    $webform = $storage->create($values);
    $webform->save();
    $this->cleanupWebforms[] = $webform;
    return $webform;
  }

  /**
   * Creates a vocabulary entity.
   *
   * @param array $values
   *   An array of values to set, keyed by property name.
   *
   * @return \Drupal\taxonomy\Entity\Vocabulary
   *   The created vocabulary entity.
   */
  protected function createVocabularyType(array $values): Vocabulary {
    $vocabulary = Vocabulary::create($values);
    $vocabulary->save();
    $this->cleanupVocabularies[] = $vocabulary;
    return $vocabulary;
  }

  /**
   * Creates a file entity.
   *
   * @param array $values
   *   An array of values to set, keyed by property name.
   *
   * @return \Drupal\file\Entity\File
   *   The created file entity.
   */
  protected function createFile(array $values): ?File {
    $type = $values['type'] ?? NULL;
    $uri = $values['uri'];

    if (empty($uri)) {
      return NULL;
    }

    if ($type == 'image') {
      $width = $values['width'] ?? 10;
      $height = $values['height'] ?? 10;
      $img = imagecreatetruecolor($width, $height);
      $bg = imagecolorallocate($img, 255, 0, 0);
      imagefill($img, 0, 0, $bg);
      imagejpeg($img, \Drupal::service('file_system')->realpath($uri));
      imagedestroy($img);
      unset($values['height']);
      unset($values['width']);
    }

    $file = File::create($values);
    $file->save();
    $this->cleanupFileEntities[] = $file;
    return $file;
  }

  /**
   * Creates a media entity.
   *
   * @param array $values
   *   An array of values to set, keyed by property name.
   *
   * @return \Drupal\media\Entity\Media
   *   The created media entity.
   */
  protected function createMedia(array $values) {
    $this->ensureOembedServices();
    $media = Media::create($values);
    $media->save();
    $this->cleanupMediaEntities[] = $media;
    return $media;
  }

  /**
   * {@inheritdoc}
   *
   * Restores all modified configuration values to their original state.
   */
  protected function tearDown(): void {
    $this->restoreConfigs();
    $this->restoreOembedServices();
    $this->cleanupDfFiles();

    $this->cleanupEntitiesByType($this->cleanupWebforms);
    $this->cleanupEntitiesByType($this->cleanupVocabularies);
    $this->cleanupEntitiesByType($this->cleanupFileEntities);
    $this->cleanupEntitiesByType($this->cleanupMediaEntities);

    parent::tearDown();
  }

  /**
   * Restores configuration values changed during the test.
   */
  private function restoreConfigs(): void {
    foreach ($this->cleanUpConfigs as $storage_key => $configs) {
      foreach ($configs as $config_name => $config_values) {
        $config = $storage_key === 'default'
          ? $this->configFactory->getEditable($config_name)
          : $this->languageManager->getLanguageConfigOverride($storage_key, $config_name);

        foreach ($config_values as $key => $value) {
          $config->set($key, $value);
        }
        $config->save();
      }
    }
    $this->cleanUpConfigs = [];
  }

  /**
   * Uninstalls the modules installed for the running test class.
   *
   * @param \Drupal\Core\Extension\ModuleInstallerInterface $moduleInstaller
   *   The module installer.
   */
  private static function uninstallClassModules(ModuleInstallerInterface $moduleInstaller): void {
    $modules = self::$classModules;
    $owner = self::$classModulesOwner;
    self::$classModules = [];
    if (!empty($modules)) {
      // One module at a time, in reverse order, the dependencies first:
      // - uninstalling vactory_publication with vactory_smart_search (or
      //   vactory_partner, vactory_tender…) in one call fails with a
      //   FieldException;
      // - with votingapi installed (dependency of vactory_academy), deleting
      //   an entity queue (vactory_testimonials) fails on MySQL: votingapi
      //   deletes the results of the subqueue, whose ID is a string.
      // Already uninstalled modules (dependents of an earlier one) are
      // skipped by the installer.
      foreach (array_reverse($modules) as $module) {
        $moduleInstaller->uninstall([$module]);
        $moduleInstaller = \Drupal::service('module_installer');
      }
      if ($owner !== NULL) {
        $owner::afterClassModulesUninstalled($modules);
      }
    }
  }

  /**
   * Runs after the modules of the class are uninstalled.
   *
   * @param string[] $modules
   *   The uninstalled modules.
   */
  protected static function afterClassModulesUninstalled(array $modules): void {
  }

  /**
   * Deletes the config shipped by modules that their uninstall left behind.
   *
   * Some content modules keep config after their uninstall (a migration
   * without dependency on the module, translations of config they do not
   * ship), so installing them again fails with PreExistingConfigException.
   * Call it from afterClassModulesUninstalled() when a later test class
   * installs the same modules. Only config/install is read: it is what the
   * install checks (config/optional is skipped when it exists).
   *
   * @param string[] $modules
   *   The uninstalled modules.
   */
  protected static function deleteConfigLeftByUninstall(array $modules): void {
    $active = \Drupal::service('config.storage');
    $extensions = \Drupal::service('extension.list.module');
    foreach ($modules as $module) {
      $dir = $extensions->getPath($module) . '/config/install';
      if (is_dir($dir)) {
        self::deleteShippedConfig(new FileStorage($dir), $active);
      }
    }
    \Drupal::configFactory()->reset();
  }

  /**
   * Deletes from the active storage the config names of a shipped storage.
   *
   * Config that other config still depends on (a field storage shared with
   * another module) is kept.
   */
  private static function deleteShippedConfig(StorageInterface $shipped, StorageInterface $active): void {
    $config_manager = \Drupal::service('config.manager');
    foreach (['', ...$shipped->getAllCollectionNames()] as $collection) {
      $from = $shipped->createCollection($collection);
      $to = $active->createCollection($collection);
      $names = array_filter($from->listAll(), fn($name) => $to->exists($name));
      if ($collection === '') {
        $names = array_filter($names, fn($name) => !$config_manager->findConfigEntityDependencies('config', [$name]));
      }
      array_map([$to, 'delete'], $names);
    }
  }

  /**
   * Removes temporary DF directories.
   */
  private function cleanupDfFiles(): void {
    foreach ($this->createdDfFiles as $dfPath) {
      if (file_exists($dfPath)) {
        $this->removeDirectory($dfPath);
      }
    }
    $this->createdDfFiles = [];
  }

  /**
   * Deletes entities from a list.
   */
  private function cleanupEntitiesByType(array &$entities): void {
    foreach ($entities as $e) {
      $e->delete();
    }
    $entities = [];
  }

}
