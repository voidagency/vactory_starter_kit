<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\MenusEndpointTrait;

/**
 * The /_translations endpoint read by the front, and its cache.
 *
 * Characterization of the answer (Redmine #72868): the same entries before
 * and after the endpoint became cacheable. The answer is then served by the
 * page cache, and a translation saved by the live edit mode or keys added by
 * the import form are seen at the next request.
 *
 * @group vactory_decoupled
 */
class TranslationsEndpointCacheTest extends VactoryExistingSiteBase {

  use MenusEndpointTrait;

  /**
   * Source strings created by the test.
   *
   * @var string[]
   */
  protected array $sources = [];

  /**
   * Source string of the test, translated in French.
   */
  protected string $source;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->source = 'vsk-72868-' . strtolower($this->randomMachineName(8));
    $this->sources[] = $this->source;
    $storage = \Drupal::service('locale.storage');
    $string = $storage->createString([
      'source' => $this->source,
      'context' => '_FRONTEND',
    ])->save();
    $storage->createTranslation([
      'lid' => $string->lid,
      'language' => 'fr',
      'translation' => 'FR ' . $this->source,
    ])->save();
    // As the locale UI and the import of translations do.
    _locale_refresh_translations(['fr'], [$string->lid]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $storage = \Drupal::service('locale.storage');
    foreach ($this->sources as $source) {
      $string = $storage->findString(['source' => $source, 'context' => '_FRONTEND']);
      if ($string) {
        $storage->deleteStrings(['lid' => $string->lid]);
      }
    }
    parent::tearDown();
  }

  /**
   * Anonymous answer: same entries, then served by the page cache.
   */
  public function testAnonymousAnswerIsCached(): void {
    $expected = [];
    foreach (array_keys(\Drupal::languageManager()->getLanguages()) as $langcode) {
      $expected[$langcode] = [
        'source' => $this->source,
        'translation' => $langcode === 'fr' ? 'FR ' . $this->source : $this->source,
      ];
    }
    $this->assertSame($expected, $this->entries($this->source));
    $this->entries($this->source);
    $this->assertSame('HIT', $this->getSession()->getResponseHeader('X-Drupal-Cache'), 'Served by the page cache.');
  }

  /**
   * Keys added by the import form are in the next answer.
   */
  public function testImportedKeyIsSeen(): void {
    $this->entries($this->source);
    $key = 'vsk-72868-import-' . strtolower($this->randomMachineName(8));
    $this->sources[] = $key;

    $this->loginAs($this->createUser(['translate interface', 'access administration pages']));
    $this->drupalGet('/admin/config/regional/translate/import_frontend');
    $this->submitForm(['keywords' => $key], 'Save configuration');
    $this->newBrowserSession();

    $entries = $this->entries($key);
    $this->assertSame(['source' => $key, 'translation' => $key], $entries['fr'] ?? NULL);
  }

  /**
   * A translation saved by the live edit mode is in the next answer.
   */
  public function testLiveEditTranslationIsSeen(): void {
    $this->entries($this->source);

    $this->loginAs($this->createUser(['edit content live mode']));
    $this->getSession()->getDriver()->getClient()->request(
      'POST',
      $this->baseUrl . '/fr/api/edit_live_mode',
      [],
      [],
      ['CONTENT_TYPE' => 'application/json'],
      json_encode([
        'type' => 'i18n',
        'id' => $this->source,
        'content' => 'Live ' . $this->source,
      ]),
    );
    $this->assertSession()->statusCodeEquals(200);
    $this->newBrowserSession();

    $this->assertSame('Live ' . $this->source, $this->entries($this->source)['fr']['translation'] ?? NULL);
  }

  /**
   * The live edit markers go to the users allowed to edit, and to them only.
   */
  public function testLiveModeMarkersFollowPermissions(): void {
    $this->modifyConfigValue('vactory_dynamic_field.settings', 'decoupled_edit_live_mode', TRUE);
    $editor = $this->createUser(['edit content live mode']);
    $visitor = $this->createUser([]);
    $live = '{LiveModeI18n id="' . $this->source . '"}FR ' . $this->source . '{/LiveModeI18n}';

    $this->assertSame($live, $this->entries($this->source, $editor)['fr']['translation'] ?? NULL);
    $this->assertSame('FR ' . $this->source, $this->entries($this->source, $visitor)['fr']['translation'] ?? NULL);
    // Another editor (a one-time link logs a user in once): same permissions,
    // same answer, from the cache.
    $this->assertSame($live, $this->entries($this->source, $this->createUser(['edit content live mode']))['fr']['translation'] ?? NULL);
  }

  /**
   * The entries of a source string in each language, read over HTTP.
   *
   * @return array
   *   The entries ("source", "translation") keyed by language.
   */
  private function entries(string $source, ?AccountInterface $account = NULL): array {
    $this->newBrowserSession();
    if ($account) {
      $this->loginAs($account);
    }
    $this->drupalGet('/_translations');
    $this->assertSession()->statusCodeEquals(200);
    $data = json_decode($this->getSession()->getPage()->getContent(), TRUE);
    $this->assertSame(['resources'], array_keys($data));
    $entries = [];
    foreach ($data['resources'] as $resource) {
      $this->assertSame(['locale', 'translations'], array_keys($resource));
      foreach ($resource['translations'] as $entry) {
        if ($entry['source'] === $source) {
          $entries[$resource['locale']] = $entry;
        }
      }
    }
    return $entries;
  }

  /**
   * A new browser session, without cookie.
   */
  private function newBrowserSession(): void {
    $this->getSession()->reset();
    $this->loggedInUser = FALSE;
  }

}
