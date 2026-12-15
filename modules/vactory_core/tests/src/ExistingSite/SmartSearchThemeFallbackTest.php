<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Smart search results rendered by a theme without twigComponents.
 *
 * The smart_search templates of the content modules embed the
 * article-smart-search component of the vactory theme. Under a theme that
 * does not declare the "twigComponents" namespace (vactory_lite, stark), the
 * search page answered 500 as soon as it listed one of these contents. They
 * fall back on the shared card of vactory_core (Redmine #72462).
 *
 * @group vactory_core
 */
class SmartSearchThemeFallbackTest extends VactoryExistingSiteBase {

  /**
   * Content types rendered in the smart_search view mode, by module.
   */
  private const BUNDLES = [
    'vactory_academy' => 'vactory_academy',
    'vactory_annual_report' => 'vactory_annual_report',
    'vactory_blog' => 'vactory_blog',
    'vactory_event' => 'vactory_event',
    'vactory_faq' => 'vactory_faq',
    'vactory_forums' => 'vactory_forum',
    'vactory_glossary' => 'vactory_glossary',
    'vactory_governance' => 'vactory_governance',
    'vactory_job_ads' => 'vactory_job_ads',
    'vactory_page' => 'vactory_page',
    'vactory_partner' => 'vactory_partner',
    'vactory_publication' => 'vactory_publication',
    'vactory_tender' => 'vactory_tender',
    'vactory_testimonials' => 'vactory_testimonials',
  ];

  /**
   * {@inheritdoc}
   *
   * The modules of the content types above, except vactory_blog,
   * vactory_event, vactory_faq, vactory_publication and vactory_academy:
   * their types are checked only when already enabled.
   * - ListingThemeFallbackTest installs the first four before this class, and
   *   their uninstall leaves config behind (installing them again fails with
   *   PreExistingConfigException); vactory_publication uninstalled with
   *   vactory_smart_search fails too (FieldException).
   * - vactory_academy needs rate and votingapi: with votingapi installed,
   *   deleting an entity subqueue (uninstall of vactory_testimonials, tests
   *   of the next classes) fails on MySQL, its ID being a string.
   * The dependencies of vactory_smart_search are listed to be uninstalled
   * after the class with it.
   */
  protected array $modulesToInstall = [
    'views_autocomplete_filters',
    'vactory_frequent_searches',
    'vactory_smart_search',
    'vactory_annual_report',
    'vactory_forums',
    'vactory_glossary',
    'vactory_governance',
    'vactory_job_ads',
    'vactory_page',
    'vactory_partner',
    'vactory_tender',
    'vactory_testimonials',
  ];

  /**
   * The default theme before the test.
   *
   * @var string|null
   */
  private ?string $originalTheme = NULL;

  /**
   * Themes installed by the test, uninstalled after it.
   *
   * @var string[]
   */
  private array $installedThemes = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalTheme = \Drupal::config('system.theme')->get('default');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalTheme !== NULL) {
      \Drupal::configFactory()->getEditable('system.theme')
        ->set('default', $this->originalTheme)
        ->save();
    }
    if ($this->installedThemes) {
      \Drupal::service('theme_installer')->uninstall($this->installedThemes);
    }
    parent::tearDown();
  }

  /**
   * Themes without the twigComponents namespace.
   */
  public static function themesWithoutComponents(): array {
    return [
      // Theme of the projects (vactory8), absent from some sites.
      'vactory_lite' => ['vactory_lite'],
      // Core theme, always available.
      'stark' => ['stark'],
    ];
  }

  /**
   * The search page answers 200 and shows each content, with the shared card.
   *
   * @dataProvider themesWithoutComponents
   */
  public function testResultsWithoutComponents(string $theme): void {
    $this->useDefaultTheme($theme);
    $words = $this->createIndexedContent();

    $failures = [];
    foreach ($words as $bundle => $word) {
      $this->drupalGet('/smart-search', ['query' => ['search_api_fulltext' => $word]]);
      $status = $this->getSession()->getStatusCode();
      $shown = str_contains($this->getSession()->getPage()->getContent(), "Smart search $word");
      if ($status !== 200 || !$shown) {
        $failures[] = "$bundle: $status" . ($shown ? '' : ', content not shown');
      }
    }
    $this->assertSame([], $failures, "Smart search under the $theme theme.");
    $this->drupalGet('/smart-search', ['query' => ['search_api_fulltext' => $words['vactory_tender']]]);
    $this->assertSession()->elementExists('css', 'article.card.card--tender');
  }

  /**
   * The vactory theme keeps its own component.
   */
  public function testResultsWithVactoryTheme(): void {
    $this->useDefaultTheme('vactory');
    $words = $this->createIndexedContent();

    $this->drupalGet('/smart-search', ['query' => ['search_api_fulltext' => $words['vactory_tender']]]);
    $this->assertSession()->statusCodeEquals(200);
    // card--inline is added by the component of the vactory theme only.
    $this->assertSession()->elementExists('css', 'article.card--tender.card--inline');
  }

  /**
   * Installs the theme if needed and makes it the default theme.
   */
  private function useDefaultTheme(string $theme): void {
    if (!isset(\Drupal::service('extension.list.theme')->getList()[$theme])) {
      $this->markTestSkipped("The $theme theme is not available on this site.");
    }
    if (!\Drupal::service('theme_handler')->themeExists($theme)) {
      \Drupal::service('theme_installer')->install([$theme]);
      $this->installedThemes[] = $theme;
    }
    \Drupal::configFactory()->getEditable('system.theme')->set('default', $theme)->save();
  }

  /**
   * Creates and indexes a published content of each type.
   *
   * @return string[]
   *   A word found in the title of each content only, keyed by content type.
   */
  private function createIndexedContent(): array {
    $thematic = Term::create([
      'vid' => 'vactory_ar_thematic',
      'name' => 'Thematic ' . $this->randomMachineName(8),
    ]);
    $thematic->save();
    $this->markEntityForCleanup($thematic);
    $extra = [
      // Read by the preprocess hooks of these modules.
      'vactory_academy' => ['field_vactory_instructor' => $this->createUser()->id()],
      'vactory_annual_report' => ['field_ar_thematic' => $thematic->id()],
    ];
    $words = [];
    $moduleHandler = \Drupal::moduleHandler();
    foreach (self::BUNDLES as $module => $bundle) {
      if (!$moduleHandler->moduleExists($module)) {
        continue;
      }
      $words[$bundle] = strtolower($this->randomMachineName(12));
      $this->createNode([
        'type' => $bundle,
        'title' => 'Smart search ' . $words[$bundle],
        'status' => 1,
        'moderation_state' => 'published',
        'langcode' => \Drupal::languageManager()->getDefaultLanguage()->getId(),
      ] + ($extra[$bundle] ?? []));
    }
    \Drupal::entityTypeManager()->getStorage('search_api_index')
      ->load('default_content_index')
      ->indexItems();
    return $words;
  }

}
