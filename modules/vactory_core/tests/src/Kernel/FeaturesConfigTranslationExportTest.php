<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Archiver\ArchiveTar;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Features exports the translations of a config (patch of the profile).
 *
 * The profile patches drupal/features (drupal.org #2869336, file
 * patches/contrib/features-2869336-export-config-translation.patch): the
 * export of a feature adds, next to config/install/NAME.yml, the translation
 * of each language in config/install/language/LANGCODE/NAME.yml, as a config
 * export does. Only the language collections (language.LANGCODE) are
 * exported: the first version of the patch kept every collection whose name
 * contains "language" (Redmine #72703).
 *
 * The export goes through the features generator (archive method), which
 * prepares the files of the package as drush features:export does.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class FeaturesConfigTranslationExportTest extends KernelTestBase {

  /**
   * Machine name of the exported feature.
   */
  protected const PACKAGE = 'vactory_core_translation_test';

  /**
   * Collection whose name contains "language" but is not a language.
   */
  protected const OTHER_COLLECTION = 'vactory_core_test.language_settings';

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'config_update',
    'features',
    'language',
    'system',
    'user',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['features', 'language', 'system']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('system.site')->set('name', 'My site')->save();
    $this->container->get('language_manager')
      ->getLanguageConfigOverride('fr', 'system.site')
      ->set('name', 'Mon site')
      ->save();
    // Same config name in a collection that is not a translation.
    $this->container->get('config.storage')
      ->createCollection(self::OTHER_COLLECTION)
      ->write('system.site', ['name' => 'Not a translation']);

    $manager = $this->container->get('features.manager');
    $manager->initPackage(self::PACKAGE, 'Translation test');
    $package = $manager->getPackage(self::PACKAGE);
    $package->appendConfig('system.site');
    $manager->setPackage($package);
  }

  /**
   * The fr translation is exported, the other collection is not.
   */
  public function testExportAddsLanguageCollectionsOnly(): void {
    $files = $this->export();
    $install = self::PACKAGE . '/config/install';

    $this->assertSame('My site', Yaml::decode($files[$install . '/system.site.yml'])['name']);
    $translation = $install . '/language/fr/system.site.yml';
    $this->assertArrayHasKey($translation, $files, 'The fr translation of the config is exported.');
    $this->assertSame(['name' => 'Mon site'], Yaml::decode($files[$translation]));
    $other = $install . '/' . str_replace('.', '/', self::OTHER_COLLECTION) . '/system.site.yml';
    $this->assertArrayNotHasKey($other, $files, 'A collection that only contains "language" in its name is not exported.');
  }

  /**
   * Exports the feature with the archive method of the features generator.
   *
   * The "write" method of drush features:export writes into the Drupal root
   * of the site; the archive method, the download of the export form, goes
   * through the same files of the package and writes to the temporary
   * directory of the test.
   *
   * @return string[]
   *   The content of each exported file, keyed by its path in the archive.
   */
  protected function export(): array {
    $bundle = $this->container->get('features_assigner')->getBundle();
    $this->container->get('features_generator')->generatePackages('archive', $bundle, [self::PACKAGE]);
    $archive = new ArchiveTar($this->container->get('file_system')->getTempDirectory() . '/' . self::PACKAGE . '.tar.gz');
    $files = [];
    foreach ($archive->listContent() as $file) {
      $files[$file['filename']] = $archive->extractInString($file['filename']);
    }
    return $files;
  }

}
