<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Cache\Cache;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Update 10003 of vactory_core, run by drush updb before the post updates.
 *
 * On a French site, the views shipped in English are switched to
 * langcode: fr but keep the English value of their translatable strings.
 * Each time such a view is saved (post updates of core and contrib during
 * drush updb, or the views UI), locale copies its values as the French
 * translation: the English value overwrites the translation, even a
 * customized one. The update replaces, in the views followed by locale, the
 * values still equal to the English source by the translation already on the
 * site, in each language of the view (active config and overrides).
 *
 * Redmine #72443.
 *
 * @group vactory_core
 */
class ViewsTranslationSourceUpdateTest extends VactoryExistingSiteBase {

  /**
   * Update under test.
   */
  private const UPDATE = 10003;

  /**
   * View shipped in English by core, followed by locale.
   */
  private const VIEW = 'views.view.user_admin_people';

  /**
   * View shipped in French by the profile, not followed by locale.
   */
  private const FR_VIEW = 'views.view.vactory_cross_content';

  /**
   * Core post update that saves the table views without CSS class.
   */
  private const POST_UPDATE = 'views_post_update_table_css_class';

  /**
   * Keys of the view under test.
   */
  private const PAST_FORMAT = ['display', 'default', 'display_options', 'fields', 'access', 'settings', 'past_format'];
  private const LAST_ACCESS = ['display', 'default', 'display_options', 'fields', 'access', 'label'];
  private const USERNAME = ['display', 'default', 'display_options', 'fields', 'name', 'label'];
  private const ROLES = ['display', 'default', 'display_options', 'fields', 'roles_target_id', 'label'];
  private const MEMBER_FOR = ['display', 'default', 'display_options', 'fields', 'created', 'label'];
  private const STATUS = ['display', 'default', 'display_options', 'fields', 'status', 'label'];
  private const TABLE_CLASS = ['display', 'default', 'display_options', 'style', 'options', 'class'];

  /**
   * Translations set by the test: source => [langcode => [string, custom]].
   */
  private const TRANSLATIONS = [
    // Customized translation, value of the view still English.
    '@interval ago' => ['fr' => ['Il y a @interval (#72443)', 1]],
    // Translation not customized (imported), value still English.
    'Last access' => ['fr' => ['Dernier accès (#72443)', 0]],
    // No translation: nothing to replace.
    'Username' => ['fr' => NULL],
    // Value changed on purpose in the view: kept, and copied as translation
    // by locale at each save (behaviour of core, unchanged).
    'Roles' => ['fr' => ['Rôles (#72443)', 1]],
    // Override language.fr that repeats the English source.
    'Member for' => ['fr' => ['Membre depuis (#72443)', 1]],
    // Override language.ar of a multilingual site.
    'Status' => [
      'fr' => ['Statut (#72443)', 1],
      'ar' => ['الحالة (#72443)', 1],
    ],
    // String of the view shipped in French.
    'Cross Content' => ['fr' => ['Contenus liés (#72443)', 1]],
  ];

  /**
   * Translations expected after a save, when they differ from TRANSLATIONS.
   */
  private const EXPECTED = [
    'Roles' => ['fr' => ['Rôles du compte', 1]],
  ];

  /**
   * Raw data saved before the test: collection => name => data or FALSE.
   *
   * @var array
   */
  private array $originalConfig = [];

  /**
   * Rows of locales_target saved before the test, and their lids.
   *
   * @var array
   */
  private array $originalTargets = [];

  /**
   * Lids of the strings touched by the test.
   *
   * @var int[]
   */
  private array $lids = [];

  /**
   * Lids of the source strings of the test that existed before it.
   *
   * @var int[]
   */
  private array $existingSources = [];

  /**
   * Installed schema version of vactory_core before the test.
   *
   * @var int
   */
  private int $originalVersion;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->originalVersion)) {
      foreach ($this->originalConfig as $collection => $names) {
        foreach ($names as $name => $data) {
          $this->writeRaw($collection, $name, $data);
        }
      }
      $this->restoreTargets();
      \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_core', $this->originalVersion);
    }
    parent::tearDown();
  }

  /**
   * Drush updb keeps the translations, in each language of the view.
   */
  public function testUpdbKeepsInterfaceTranslations(): void {
    $this->prepareSite();

    $this->drush('updb -y');

    $this->assertNotContains(self::POST_UPDATE, \Drupal::service('update.post_update_registry')->getPendingUpdateFunctions(), 'The core post update ran.');
    $this->assertSame('', $this->value('', self::VIEW, self::TABLE_CLASS), 'The post update saved the view.');
    $this->assertTranslationsKept('after drush updb');

    // Source of the view fixed, in each language.
    $this->assertSame('Il y a @interval (#72443)', $this->value('', self::VIEW, self::PAST_FORMAT));
    $this->assertSame('Dernier accès (#72443)', $this->value('', self::VIEW, self::LAST_ACCESS));
    $this->assertSame('Username', $this->value('', self::VIEW, self::USERNAME), 'No translation: value kept.');
    $this->assertSame('Rôles du compte', $this->value('', self::VIEW, self::ROLES), 'Value changed on purpose: kept.');
    $this->assertSame('Membre depuis (#72443)', $this->value('language.fr', self::VIEW, self::MEMBER_FOR));
    $this->assertSame('الحالة (#72443)', $this->value('language.ar', self::VIEW, self::STATUS));
    $this->assertSame('Cross Content', $this->value('', self::FR_VIEW, ['label']), 'View shipped in French: not changed.');

    // A later save, as in the views UI, keeps them too.
    \Drupal::entityTypeManager()->getStorage('view')->resetCache();
    \Drupal::entityTypeManager()->getStorage('view')->load('user_admin_people')->save();
    \Drupal::languageManager()->getLanguageConfigOverride('fr', self::VIEW)->save();
    $this->assertTranslationsKept('after a new save of the view');

    // Second run: nothing to do, nothing changed.
    $before = $this->snapshot();
    \Drupal::moduleHandler()->loadInclude('vactory_core', 'install');
    $function = 'vactory_core_update_' . self::UPDATE;
    $sandbox = [];
    do {
      $message = (string) $function($sandbox);
    } while (($sandbox['#finished'] ?? 1) < 1);
    $this->assertStringContainsString('0 view', $message);
    $this->assertSame($before, $this->snapshot());
  }

  /**
   * Puts the site in the state of a French site before the upgrade.
   */
  private function prepareSite(): void {
    $registry = \Drupal::service('update.update_hook_registry');
    $this->originalVersion = (int) $registry->getInstalledVersion('vactory_core');
    $this->assertTrue(\Drupal::languageManager()->getLanguage('fr') && \Drupal::languageManager()->getLanguage('ar'), 'Languages fr and ar exist.');
    $this->assertTrue(\Drupal::service('locale.config_manager')->isSupported(self::VIEW), 'The view is followed by locale.');
    $this->assertFalse(\Drupal::service('locale.config_manager')->isSupported(self::FR_VIEW), 'The French view is not followed by locale.');

    foreach (['', 'language.fr', 'language.ar'] as $collection) {
      $this->originalConfig[$collection][self::VIEW] = $this->storage($collection)->read(self::VIEW);
    }
    $this->originalConfig[''][self::FR_VIEW] = $this->storage('')->read(self::FR_VIEW);
    $this->saveTargets();

    // Written directly, as the site stores them: the save events would write
    // translations before the test sets them.
    $view = $this->originalConfig[''][self::VIEW];
    $view['langcode'] = 'fr';
    $view = $this->setValue($view, self::PAST_FORMAT, '@interval ago');
    $view = $this->setValue($view, self::LAST_ACCESS, 'Last access');
    $view = $this->setValue($view, self::USERNAME, 'Username');
    $view = $this->setValue($view, self::ROLES, 'Rôles du compte');
    $view = $this->unsetValue($view, self::TABLE_CLASS);
    $this->writeRaw('', self::VIEW, $view);
    $this->writeRaw('language.fr', self::VIEW, $this->setValue([], self::MEMBER_FOR, 'Member for'));
    $this->writeRaw('language.ar', self::VIEW, $this->setValue([], self::STATUS, 'Status'));
    $news = $this->originalConfig[''][self::FR_VIEW];
    $news['label'] = 'Cross Content';
    $this->writeRaw('', self::FR_VIEW, $news);

    foreach (self::TRANSLATIONS as $source => $languages) {
      foreach ($languages as $langcode => $translation) {
        $this->setTranslation($source, $langcode, $translation);
      }
    }

    $registry->setInstalledVersion('vactory_core', self::UPDATE - 1);
    $post_updates = \Drupal::keyValue('post_update');
    $post_updates->set('existing_updates', array_values(array_diff($post_updates->get('existing_updates', []), [self::POST_UPDATE])));
  }

  /**
   * Asserts that the translations set by the test are unchanged.
   */
  private function assertTranslationsKept(string $when): void {
    foreach (self::TRANSLATIONS as $source => $languages) {
      foreach ($languages as $langcode => $expected) {
        $expected = self::EXPECTED[$source][$langcode] ?? $expected;
        $translation = \Drupal::service('locale.storage')->findTranslation([
          'source' => $source,
          'context' => '',
          'language' => $langcode,
        ]);
        $found = $translation && !$translation->isNew() && $translation->getString() !== '';
        $actual = $found ? [$translation->getString(), (int) $translation->customized] : NULL;
        $this->assertSame($expected, $actual, "Translation of « $source » in $langcode, $when.");
      }
    }
  }

  /**
   * Sets, or removes, the translation of a source string.
   */
  private function setTranslation(string $source, string $langcode, ?array $translation): void {
    $storage = \Drupal::service('locale.storage');
    $values = ['source' => $source, 'context' => ''];
    $string = $storage->findString($values) ?: $storage->createString($values)->save();
    $existing = $storage->findTranslation(['lid' => $string->getId(), 'language' => $langcode]);
    if ($existing && !$existing->isNew()) {
      $existing->delete();
    }
    if ($translation) {
      $storage->createTranslation([
        'lid' => $string->getId(),
        'language' => $langcode,
        'translation' => $translation[0],
        'customized' => $translation[1],
      ])->save();
    }
    Cache::invalidateTags(['locale']);
  }

  /**
   * Saves the translations of the strings that the test or the bug touch.
   */
  private function saveTargets(): void {
    $database = \Drupal::database();
    $lids = $database->select('locales_location', 'l')
      ->fields('l', ['sid'])
      ->condition('l.type', 'configuration')
      ->condition('l.name', [self::VIEW, self::FR_VIEW], 'IN')
      ->execute()
      ->fetchCol();
    $sources = $database->select('locales_source', 's')->fields('s', ['lid'])->condition('s.source', array_keys(self::TRANSLATIONS), 'IN')->execute()->fetchCol();
    $this->existingSources = array_map('intval', $sources);
    $this->lids = array_map('intval', array_unique(array_merge($lids, $sources)));
    if ($this->lids) {
      $this->originalTargets = $database->select('locales_target', 't')->fields('t')->condition('t.lid', $this->lids, 'IN')->execute()->fetchAll(\PDO::FETCH_ASSOC);
    }
  }

  /**
   * Puts back the translations saved before the test.
   */
  private function restoreTargets(): void {
    $database = \Drupal::database();
    $created = $database->select('locales_source', 's')->fields('s', ['lid'])->condition('s.source', array_keys(self::TRANSLATIONS), 'IN')->execute()->fetchCol();
    $lids = array_unique(array_merge($this->lids, array_map('intval', $created)));
    if ($lids) {
      $database->delete('locales_target')->condition('lid', $lids, 'IN')->execute();
    }
    foreach ($this->originalTargets as $row) {
      $database->insert('locales_target')->fields($row)->execute();
    }
    $new_sources = array_diff(array_map('intval', $created), $this->existingSources);
    if ($new_sources) {
      $database->delete('locales_location')->condition('sid', $new_sources, 'IN')->execute();
      $database->delete('locales_source')->condition('lid', $new_sources, 'IN')->execute();
    }
    Cache::invalidateTags(['locale']);
  }

  /**
   * Returns the stored data of the view, in each collection.
   */
  private function snapshot(): array {
    $data = [];
    foreach (['', 'language.fr', 'language.ar'] as $collection) {
      $data[$collection] = $this->storage($collection)->read(self::VIEW);
    }
    return $data;
  }

  /**
   * Returns a stored value.
   */
  private function value(string $collection, string $name, array $parents): mixed {
    $data = $this->storage($collection)->read($name) ?: [];
    foreach ($parents as $key) {
      if (!is_array($data) || !array_key_exists($key, $data)) {
        return NULL;
      }
      $data = $data[$key];
    }
    return $data;
  }

  /**
   * Returns the config storage of a collection.
   */
  private function storage(string $collection) {
    return \Drupal::service('config.storage')->createCollection($collection);
  }

  /**
   * Writes, or deletes, stored config without events, then clears caches.
   */
  private function writeRaw(string $collection, string $name, array|false $data): void {
    $storage = $this->storage($collection);
    if ($data === FALSE) {
      $storage->delete($name);
    }
    else {
      $storage->write($name, $data);
    }
    \Drupal::configFactory()->reset($name);
    \Drupal::entityTypeManager()->getStorage('view')->resetCache();
    Cache::invalidateTags(['config:' . $name]);
  }

  /**
   * Sets a nested value.
   */
  private function setValue(array $data, array $parents, string $value): array {
    $ref = &$data;
    foreach ($parents as $key) {
      $ref = &$ref[$key];
    }
    $ref = $value;
    return $data;
  }

  /**
   * Removes a nested value.
   */
  private function unsetValue(array $data, array $parents): array {
    $last = array_pop($parents);
    $ref = &$data;
    foreach ($parents as $key) {
      $ref = &$ref[$key];
    }
    unset($ref[$last]);
    return $data;
  }

  /**
   * Runs a drush command on the site.
   */
  private function drush(string $command): void {
    $candidates = [
      DRUPAL_ROOT . '/vendor/bin/drush',
      dirname(DRUPAL_ROOT) . '/vendor/bin/drush',
    ];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' ' . $command . ' 2>&1', $output, $code);
    $this->assertSame(0, $code, implode("\n", $output));
  }

}
