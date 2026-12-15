<?php

namespace Drupal\vactory_core\Update;

use Drupal\Core\Cache\Cache;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\StorageInterface;
use Drupal\language\ConfigurableLanguageManagerInterface;
use Drupal\locale\LocaleConfigManager;

/**
 * Puts the translation already on the site in the source of the views.
 *
 * A view shipped in English and followed by locale, switched to the language
 * of the site (langcode: fr), may keep the English value of a translatable
 * string. Each save of the view (post updates, views UI) makes locale copy
 * that value as the translation, and the English value overwrites it, even a
 * customized one. Here, a value still equal to its English source is replaced
 * by the translation of that string in the language of the stored data
 * (active config, and each language override). Values changed on purpose,
 * strings without translation and views not followed by locale are left as
 * they are.
 *
 * Redmine #72443.
 *
 * @internal
 */
final class ViewTranslationSourceFixer {

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly StorageInterface $configStorage,
    private readonly LocaleConfigManager $localeConfigManager,
    private readonly ConfigurableLanguageManagerInterface $languageManager,
  ) {}

  /**
   * Creates the fixer from the container.
   */
  public static function create(): self {
    return new self(
      \Drupal::configFactory(),
      \Drupal::service('config.storage'),
      \Drupal::service('locale.config_manager'),
      \Drupal::languageManager(),
    );
  }

  /**
   * Returns the names of the views of the site.
   *
   * @return string[]
   *   Config names.
   */
  public function viewNames(): array {
    return $this->configFactory->listAll('views.view.');
  }

  /**
   * Fixes one view, in each of its languages.
   *
   * @param string $name
   *   Config name of the view.
   *
   * @return int[]
   *   Number of values replaced, keyed by language code.
   */
  public function fixView(string $name): array {
    $translatable = $this->localeConfigManager->isSupported($name) ? $this->localeConfigManager->getTranslatableDefaultConfig($name) : [];
    if (!$translatable) {
      return [];
    }
    $changes = [];
    $active = $this->configFactory->getEditable($name);
    $langcode = (string) ($active->get('langcode') ?: 'en');
    $data = $this->replaceSources($name, $langcode, $active->get(), $translatable, $changes);
    if (!empty($changes[$langcode])) {
      // Saved as usual: locale copies back the translations, unchanged.
      $active->setData($data)->save();
    }
    foreach (array_keys($this->languageManager->getLanguages()) as $override_langcode) {
      $this->fixOverride($name, $override_langcode, $translatable, $changes);
    }
    return array_filter($changes);
  }

  /**
   * Fixes the override of a view in one language.
   */
  private function fixOverride(string $name, string $langcode, array $translatable, array &$changes): void {
    $storage = $this->languageManager->getLanguageConfigOverrideStorage($langcode);
    $data = $storage->read($name);
    if (!$data) {
      return;
    }
    $before = $changes[$langcode] ?? 0;
    $data = $this->replaceSources($name, $langcode, $data, $translatable, $changes);
    if (($changes[$langcode] ?? 0) === $before) {
      return;
    }
    // Written like locale writes its own overrides, without feeding back to
    // locale: an override saved with only some keys makes locale write the
    // value of the active config, in another language, as the translation of
    // the missing keys.
    $storage->write($name, $data);
    $this->configFactory->reset($name);
    Cache::invalidateTags(['config:' . $name]);
  }

  /**
   * Replaces the values still equal to their source by their translation.
   */
  private function replaceSources(string $name, string $langcode, array $data, array $translatable, array &$changes): array {
    if (!locale_is_translatable($langcode)) {
      return $data;
    }
    foreach ($translatable as $key => $item) {
      if (!isset($data[$key])) {
        continue;
      }
      if (is_array($item)) {
        $data[$key] = is_array($data[$key]) ? $this->replaceSources($name, $langcode, $data[$key], $item, $changes) : $data[$key];
        continue;
      }
      $source = $item->getUntranslatedString();
      $translation = $data[$key] === $source ? $this->translation($name, $langcode, $source, $item->getOption('context')) : NULL;
      if ($translation !== NULL) {
        $data[$key] = $translation;
        $changes[$langcode] = ($changes[$langcode] ?? 0) + 1;
      }
    }
    return $data;
  }

  /**
   * Returns the translation of a string on the site, if any.
   */
  private function translation(string $name, string $langcode, string $source, ?string $context): ?string {
    $translation = $this->localeConfigManager->getStringTranslation($name, $langcode, $source, $context);
    if (!$translation || $translation->isNew()) {
      return NULL;
    }
    $string = (string) $translation->getString();
    return ($string !== '' && $string !== $source) ? $string : NULL;
  }

}
