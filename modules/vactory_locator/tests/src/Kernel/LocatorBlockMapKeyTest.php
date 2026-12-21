<?php

namespace Drupal\Tests\vactory_locator\Kernel;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * The locator blocks use the Google Maps key of the site, and only that one.
 *
 * Until 3.4.1, a key written in the profile was sent to the browser when the
 * site had none (Redmine #72414). Without a key the map is not loaded: the
 * block is empty for visitors, and tells administrators where to set the key.
 *
 * @group vactory_locator
 */
class LocatorBlockMapKeyTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'block', 'vactory_locator'];

  /**
   * Block plugins tested.
   */
  private const BLOCKS = ['vactory_locator_block', 'vactory_locator_block_agence'];

  /**
   * Format of a Google API key.
   */
  private const GOOGLE_KEY = '/AIza[0-9A-Za-z_-]{35}/';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
  }

  /**
   * Builds the given block plugin.
   */
  private function build(string $plugin_id): array {
    $block = $this->container->get('plugin.manager.block')->createInstance($plugin_id, []);
    $build = $block->build();
    // Cache metadata of the plugin, as the block render array gets it.
    BubbleableMetadata::createFromObject($block)
      ->merge(BubbleableMetadata::createFromRenderArray($build))
      ->applyTo($build);
    return $build;
  }

  /**
   * Sets the key of the site.
   */
  private function setKey(string $key): void {
    $this->config('vactory_locator.settings')->set('map_api_key', $key)->save();
  }

  /**
   * The key of the site is sent to the map.
   */
  public function testConfiguredKeyIsUsed(): void {
    $this->setKey('site-key');
    foreach (self::BLOCKS as $plugin_id) {
      $build = $this->build($plugin_id);
      $this->assertSame('site-key', $build['#attached']['drupalSettings']['vactory_locator']['map_key'], $plugin_id);
      $this->assertContains('vactory_locator/vactory_locator.locator', $build['#attached']['library'], $plugin_id);
    }
  }

  /**
   * Without a key, no map and no key of the profile; visitors see nothing.
   */
  public function testNoKeyNoMap(): void {
    $this->setKey('');
    $this->setUpCurrentUser();
    foreach (self::BLOCKS as $plugin_id) {
      $build = $this->build($plugin_id);
      // The key itself is never printed.
      $this->assertSame(0, preg_match(self::GOOGLE_KEY, serialize($build)), "$plugin_id: a Google key is sent to the browser.");
      $this->assertEmpty($build['#attached']['library'] ?? [], $plugin_id);
      $this->assertEmpty($build['#attached']['drupalSettings'] ?? [], $plugin_id);
      $this->assertArrayNotHasKey('#markup', $build, $plugin_id);
      // Saving a key shows the map: the build depends on the settings.
      $this->assertContains('config:vactory_locator.settings', $build['#cache']['tags'], $plugin_id);
      $this->assertContains('user.permissions', $build['#cache']['contexts'], $plugin_id);
    }
  }

  /**
   * Without a key, administrators are told where to set it.
   */
  public function testNoKeyAdministratorMessage(): void {
    $this->setKey('');
    $this->setUpCurrentUser([], ['administer locator entity entities']);
    foreach (self::BLOCKS as $plugin_id) {
      $build = $this->build($plugin_id);
      // The key itself is never printed.
      $this->assertSame(0, preg_match(self::GOOGLE_KEY, serialize($build)), "$plugin_id: a Google key is sent to the browser.");
      $this->assertEmpty($build['#attached']['library'] ?? [], $plugin_id);
      $markup = (string) $this->container->get('renderer')->renderInIsolation($build);
      $this->assertStringContainsString('Google Maps', $markup, $plugin_id);
      $this->assertStringContainsString('/admin/config/system/locator-configuration', $markup, $plugin_id);
    }
  }

}
