<?php

namespace Drupal\Tests\vactory_news\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * News listings rendered by a theme without the twigComponents namespace.
 *
 * The news templates embed the article components of the vactory theme
 * (@twigComponents/article/…). Under a theme that does not declare that
 * namespace (vactory_lite, stark), every listing answered 500. They fall back
 * on the card of the module (Redmine #72456).
 *
 * @group vactory_news
 */
class NewsListingThemeTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_news'];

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
   * Each news listing answers 200 and shows the news, with the module card.
   *
   * @dataProvider themesWithoutComponents
   */
  public function testListingsWithoutComponents(string $theme): void {
    $this->useDefaultTheme($theme);
    $title = 'News listing ' . $this->randomMachineName(8);
    $this->createNewsNode($title);

    foreach ($this->listingPaths() as $path) {
      $this->drupalGet($path);
      $this->assertSession()->statusCodeEquals(200);
      $this->assertSession()->responseContains($title);
    }
    $this->drupalGet('/vactory/news/listing-one-column');
    $this->assertSession()->elementExists('css', 'article.card.card--news');
  }

  /**
   * The vactory theme keeps its own component.
   */
  public function testListingWithVactoryTheme(): void {
    $this->useDefaultTheme('vactory');
    $title = 'News listing ' . $this->randomMachineName(8);
    $this->createNewsNode($title);

    $this->drupalGet('/vactory/news/listing-one-column');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains($title);
    // card--inline is added by the component of the vactory theme only.
    $this->assertSession()->elementExists('css', 'article.card--news.card--inline');
  }

  /**
   * Paths of the news listings (page displays of the view).
   *
   * @return string[]
   *   The paths.
   */
  private function listingPaths(): array {
    return [
      '/vactory/news/listing-one-column',
      '/vactory/news/listing-two-columns',
      '/vactory/news/listing-three-columns',
      '/vactory/news/listing-masonry',
    ];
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
   * Creates a published news.
   */
  private function createNewsNode(string $title): void {
    $this->createNode([
      'type' => 'vactory_news',
      'title' => $title,
      'status' => 1,
      'moderation_state' => 'published',
    ]);
  }

}
