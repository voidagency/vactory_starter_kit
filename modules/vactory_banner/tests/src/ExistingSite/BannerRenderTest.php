<?php

namespace Drupal\Tests\vactory_banner\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\block_content\BlockContentInterface;
use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Pages with a banner, rendered by Drupal (Redmine #72446).
 *
 * The preprocess of the block, vactory_banner_preprocess_block(), wrote
 * strings under content (content.page_title, content.video_id) and raw field
 * values in place of content.field_vactory_media: a theme that renders
 * content whole, as block.html.twig does without the banner template,
 * answered 500 ('"page_title" is an invalid render array key'). The banner
 * template is used only when the theme suggests
 * block__block_content__vactory_banner (vactory theme); the core theme Stark
 * does not. Each banner is placed in the content region of Stark, made the
 * default theme for the test.
 *
 * @group vactory_banner
 */
class BannerRenderTest extends ExistingSiteBase {

  /**
   * The default theme before the test.
   *
   * @var string
   */
  protected string $defaultTheme;

  /**
   * Whether the test installed Stark.
   *
   * @var bool
   */
  protected bool $starkInstalled = FALSE;

  /**
   * Block IDs placed by the test, deleted in tearDown().
   *
   * @var string[]
   */
  protected array $blockIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->defaultTheme = \Drupal::config('system.theme')->get('default');
    if (!\Drupal::service('theme_handler')->themeExists('stark')) {
      \Drupal::service('theme_installer')->install(['stark']);
      $this->starkInstalled = TRUE;
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::configFactory()->getEditable('system.theme')->set('default', $this->defaultTheme)->save();
    $storage = \Drupal::entityTypeManager()->getStorage('block');
    $storage->delete($storage->loadMultiple($this->blockIds));
    if ($this->starkInstalled) {
      \Drupal::service('theme_installer')->uninstall(['stark']);
    }
    parent::tearDown();
  }

  /**
   * A page with a banner, in a theme that renders content whole: no 500.
   *
   * The title of the banner is printed by content.
   */
  public function testPageInThemeRenderingContent(): void {
    $title = 'Banner title ' . $this->randomMachineName();
    $this->placeBanner('stark', ['field_vactory_title' => $title]);
    $this->setDefaultTheme('stark');

    $this->drupalGet(Url::fromRoute('user.login'));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($title);
  }

  /**
   * A node page with a banner image, in a theme that renders content whole.
   *
   * The media of the node replace those of the banner as raw field values:
   * not printed, no 500. The banner title of the node is printed.
   */
  public function testNodePageWithBannerImageInThemeRenderingContent(): void {
    $this->placeBanner('stark', ['field_vactory_title' => 'Banner title']);
    $node = $this->createBannerNode();
    $this->setDefaultTheme('stark');

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains($node->get('node_banner_title')->value);
  }

  /**
   * The banner template prints the title in its h1 (vactory theme).
   *
   * The title of the banner, then on a node page the banner title of the
   * node.
   */
  public function testBannerTemplatePrintsTitle(): void {
    if (!\Drupal::service('theme_handler')->themeExists('vactory')) {
      $this->markTestSkipped('The vactory theme suggests the banner template.');
    }
    $title = 'Banner title ' . $this->randomMachineName();
    $this->placeBanner('vactory', ['field_vactory_title' => $title]);
    $this->setDefaultTheme('vactory');
    $node = $this->createBannerNode(FALSE);

    $this->drupalGet(Url::fromRoute('user.login'));
    $this->assertSession()->statusCodeEquals(200);
    $this->assertBannerTitle($title);

    $this->drupalGet($node->toUrl());
    $this->assertSession()->statusCodeEquals(200);
    $this->assertBannerTitle($node->get('node_banner_title')->value);
  }

  /**
   * The rendered banner varies by route: its title and media follow the page.
   *
   * Without the route cache context, the render cache served the banner of
   * the first page read to every page (title, then node banner title). The
   * cacheability is read on the rendered block, whatever the cache backend
   * of the site (the render cache is off on local stacks, on in CI).
   */
  public function testRenderedBannerVariesByRoute(): void {
    $banner = $this->createBanner(['field_vactory_title' => 'Banner title']);
    $block = Block::create([
      'id' => 'banner_72446_' . strtolower($this->randomMachineName()),
      'theme' => $this->defaultTheme,
      'region' => 'content',
      'plugin' => 'block_content:' . $banner->uuid(),
      'settings' => [
        'id' => 'block_content:' . $banner->uuid(),
        'label' => $banner->label(),
        'label_display' => FALSE,
        'provider' => 'block_content',
      ],
    ]);
    $block->save();
    $this->blockIds[] = $block->id();

    $build = \Drupal::entityTypeManager()->getViewBuilder('block')->view($block);
    \Drupal::service('renderer')->renderInIsolation($build);

    $this->assertContains('route', $build['#cache']['contexts']);
  }

  /**
   * The title is still printed by content.page_title (overridden templates).
   *
   * As {{ content.page_title }} and {{ content.page_title|raw }}; without
   * title, content.page_title is empty for |default. page_title holds the
   * same title.
   */
  public function testContentPageTitleForOverriddenTemplates(): void {
    $title = 'Banner title ' . $this->randomMachineName();
    $template = '{{ content.page_title }}|{{ content.page_title|raw }}|{{ content.page_title|default ? "yes" : "no" }}|{{ page_title }}';

    $variables = $this->preprocess($this->createBanner(['field_vactory_title' => $title]));
    $this->assertSame("$title|$title|yes|$title", $this->renderInline($template, $variables));

    $variables = $this->preprocess($this->createBanner(['field_vactory_flag' => 0]));
    $this->assertSame('||no|', $this->renderInline($template, $variables));
  }

  /**
   * Asserts that a banner of the page prints a title in its h1.
   */
  protected function assertBannerTitle(string $title): void {
    $this->assertSession()->elementExists('xpath', sprintf('//div[contains(@class, "vf-banner__title")]/h1[normalize-space(.) = "%s"]', $title));
  }

  /**
   * Creates a banner, without placement (no machine name).
   */
  protected function createBanner(array $values): BlockContentInterface {
    $banner = BlockContent::create($values + [
      'type' => 'vactory_banner',
      'info' => 'Banner ' . $this->randomMachineName(),
    ]);
    $banner->save();
    $this->markEntityForCleanup($banner);
    return $banner;
  }

  /**
   * Creates a banner and places it in the content region of a theme.
   */
  protected function placeBanner(string $theme, array $values): BlockContentInterface {
    $banner = $this->createBanner($values);
    $plugin = 'block_content:' . $banner->uuid();
    $block = Block::create([
      'id' => 'banner_72446_' . strtolower($this->randomMachineName()),
      'theme' => $theme,
      'region' => 'content',
      'weight' => -100,
      'plugin' => $plugin,
      'settings' => [
        'id' => $plugin,
        'label' => $banner->label(),
        'label_display' => FALSE,
        'provider' => 'block_content',
      ],
    ]);
    $block->save();
    $this->blockIds[] = $block->id();
    return $banner;
  }

  /**
   * Creates a published page with a banner title, and a banner image.
   *
   * Published through its workflow when the type has one (vactory_page).
   * The image references a media that does not exist: only the raw value of
   * the field is read when content is rendered whole. The banner template
   * loads the media: no image for it.
   */
  protected function createBannerNode(bool $image = TRUE): NodeInterface {
    return $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Page ' . $this->randomMachineName(),
      'status' => 1,
      'moderation_state' => 'published',
      'node_banner_title' => 'Node banner title ' . $this->randomMachineName(),
      'node_banner_image' => $image ? ['target_id' => 999999999] : [],
    ]);
  }

  /**
   * Sets the default theme of the site.
   */
  protected function setDefaultTheme(string $theme): void {
    \Drupal::configFactory()->getEditable('system.theme')->set('default', $theme)->save();
  }

  /**
   * The variables of the block template of a banner, preprocessed.
   */
  protected function preprocess(BlockContentInterface $banner): array {
    $build = \Drupal::entityTypeManager()->getViewBuilder('block_content')->view($banner);
    $variables = [
      'elements' => ['content' => $build + ['#block_content' => $banner]],
      'content' => $build,
    ];
    vactory_banner_preprocess_block($variables);
    return $variables;
  }

  /**
   * Renders an inline template with the variables of a block template.
   */
  protected function renderInline(string $template, array $variables): string {
    $build = [
      '#type' => 'inline_template',
      '#template' => $template,
      '#context' => [
        'content' => $variables['content'],
        'page_title' => $variables['page_title'],
      ],
    ];
    return trim((string) \Drupal::service('renderer')->renderInIsolation($build));
  }

}
