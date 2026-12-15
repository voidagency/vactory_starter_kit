<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Content listings rendered by a theme without the twigComponents namespace.
 *
 * The card templates of the content modules embed the article components of
 * the vactory theme (@twigComponents/article/…). Under a theme that does not
 * declare that namespace (vactory_lite, stark), every listing answered 500.
 * They fall back on the shared card of vactory_core, vactory_event on its own
 * (Redmine #72462, after #72456 for vactory_news).
 *
 * @group vactory_core
 */
class ListingThemeFallbackTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_announcements',
    'vactory_blog',
    'vactory_event',
    'vactory_faq',
    'vactory_press_kit',
    'vactory_press_release',
    'vactory_publication',
    'vactory_publication_prive',
  ];

  /**
   * Listings of each content type: paths of the page displays of its view.
   *
   * Left out: the listing-masonry page of vactory_event, whose date filter
   * fails ("Invalid date format") and lists nothing, whatever the theme; the
   * /publications page of vactory_publication (same card template as
   * listing-two-columns), whose path a page alias of the site can take (the
   * base of the local stack has one).
   */
  private const LISTINGS = [
    'announcement' => ['/annonces'],
    'vactory_blog' => [
      '/vactory/blogs/listing-one-column',
      '/vactory/blogs/listing-two-columns',
      '/vactory/blogs/listing-three-columns',
      '/vactory/blogs/listing-masonry',
    ],
    'vactory_event' => [
      '/vactory/events/listing-one-column',
      '/vactory/events/listing-two-columns',
      '/vactory/events/listing-three-columns',
    ],
    'vactory_faq' => ['/faq'],
    'vactory_press_kit' => [
      '/vactory/press-kit/listing-one-column',
      '/vactory/press-kit/listing-two-columns',
      '/vactory/press-kit/listing-three-columns',
      '/vactory/press-kit/listing-masonry',
    ],
    'vactory_press_release' => [
      '/vactory/press-release/listing-one-column',
      '/vactory/press-release/listing-two-columns',
      '/vactory/press-release/listing-three-columns',
    ],
    'vactory_publication' => [
      '/vactory/publication/listing-one-column',
      '/vactory/publication/listing-two-columns',
      '/vactory/publication/listing-masonry',
    ],
    'vactory_publication_prive' => [
      '/publications-privées',
      '/espace-privé/publications',
    ],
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
  protected static function afterClassModulesUninstalled(array $modules): void {
    // ListingThemeFallbackTest and SmartSearchThemeFallbackTest install the
    // same content modules, which leave config behind at uninstall.
    self::deleteConfigLeftByUninstall($modules);
  }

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
   * Each listing answers 200 and shows its content, with the module card.
   *
   * @dataProvider themesWithoutComponents
   */
  public function testListingsWithoutComponents(string $theme): void {
    $this->useDefaultTheme($theme);
    $titles = $this->createListedContent();

    $failures = [];
    foreach (self::LISTINGS as $bundle => $paths) {
      foreach ($paths as $path) {
        $this->drupalGet($path);
        $status = $this->getSession()->getStatusCode();
        $shown = str_contains($this->getSession()->getPage()->getContent(), $titles[$bundle]);
        if ($status !== 200 || !$shown) {
          $failures[] = "$path: $status" . ($shown ? '' : ', content not shown');
        }
      }
    }
    $this->assertSame([], $failures, "Listings under the $theme theme.");
    $this->drupalGet('/vactory/blogs/listing-one-column');
    $this->assertSession()->elementExists('css', 'article.card.card--blog');
  }

  /**
   * The vactory theme keeps its own components.
   */
  public function testListingsWithVactoryTheme(): void {
    $this->useDefaultTheme('vactory');
    $titles = $this->createListedContent();

    $this->drupalGet('/vactory/blogs/listing-one-column');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains($titles['vactory_blog']);
    // card--inline is added by the component of the vactory theme only.
    $this->assertSession()->elementExists('css', 'article.card--blog.card--inline');
    $this->drupalGet('/vactory/events/listing-one-column');
    $this->assertSession()->statusCodeEquals(200);
    // The date overlay of the event component of the vactory theme.
    $this->assertSession()->elementExists('css', 'article.card--event.card--inline .card__event__overlay');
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
   * Creates a published content of each listed type, logs in its reader.
   *
   * @return string[]
   *   Titles of the contents, keyed by content type.
   */
  private function createListedContent(): array {
    $suffix = $this->randomMachineName(8);
    $titles = [];
    foreach (array_keys(self::LISTINGS) as $bundle) {
      $titles[$bundle] = "Listing $bundle $suffix";
    }
    $display = Term::create([
      'vid' => 'affichage_de_l_annonce',
      'name' => "30 days $suffix",
      'field_nombre_en_jours' => 30,
    ]);
    $display->save();
    $this->markEntityForCleanup($display);
    // Private publications are listed for the users they name.
    $reader = $this->createUser();
    $extra = [
      // Read by the presave hook of vactory_announcements.
      'announcement' => ['field_ad_display' => $display->id()],
      'vactory_event' => [
        'field_vactory_date_interval' => [
          'value' => '2030-01-10T10:00:00',
          'end_value' => '2030-01-12T18:00:00',
        ],
      ],
      'vactory_publication_prive' => [
        'field_publication_prive_users' => $reader->id(),
      ],
    ];
    foreach ($titles as $bundle => $title) {
      $this->createNode([
        'type' => $bundle,
        'title' => $title,
        'status' => 1,
        'langcode' => \Drupal::languageManager()->getDefaultLanguage()->getId(),
      ] + ($extra[$bundle] ?? []));
    }
    // The FAQ listing is a Search API view.
    \Drupal::entityTypeManager()->getStorage('search_api_index')
      ->load('vactory_faq_index')
      ->indexItems();
    $this->drupalLogin($reader);
    return $titles;
  }

}
