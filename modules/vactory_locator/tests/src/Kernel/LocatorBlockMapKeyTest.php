<?php

namespace Drupal\Tests\vactory_locator\Kernel;

use Drupal\Core\Render\BubbleableMetadata;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The locator blocks use the Google Maps key of the site, and only that one.
 *
 * Until 3.4.1, a key written in the profile was sent to the browser when the
 * site had none (Redmine #72414). Without a key the map is not loaded: the
 * block is empty for visitors, and tells administrators where to set the key.
 *
 * @group vactory_locator
 */
#[RunTestsInSeparateProcesses]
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
   * The settings of the map, from the block and the locator settings.
   *
   * Characterization of the build (Sonar refactoring of Redmine #72414): empty
   * values take their default, the others are passed as is.
   */
  public function testMapSettings(): void {
    // Keys without schema (yet) in vactory_locator.settings: written in the
    // storage, as a site saved them.
    $this->container->get('config.storage')->write('vactory_locator.settings', [
      'map_api_key' => 'site-key',
      'locator_default_marker_url' => '/default-marker.png',
      'use_geolocation' => 1,
      'url_geolocation_marker' => '/geo.png',
      'map_style' => '[]',
      'enable_filter' => 0,
      'lat' => '33.5',
      'lon' => '',
      'zoom' => '7',
    ]);
    $this->container->get('config.factory')->reset('vactory_locator.settings');
    $block = $this->container->get('plugin.manager.block')->createInstance('vactory_locator_block', [
      'locator_category' => ['3', '5'],
      'locator_marker_url' => '',
      'locator_marker_height' => '40',
      'locator_cluster_url' => '/cluster.png',
      'activate_overlay' => 1,
      'google_places' => 0,
      'picture_overlay_url' => '/overlay.png',
      'btn_overlay' => 'Go',
    ]);
    $build = $block->build();
    $this->assertFalse($build['#enable_filter']);
    $this->assertStringEndsWith('/vactory/locator/list/3%2C5', $build['#url']);
    $this->assertSame([
      'picture_overlay' => '/overlay.png',
      'picture_overlay_mobile' => '',
      'btn_overlay' => 'Go',
      'isOverlayActivated' => 1,
      'is_google_places' => 0,
      'is_google_places_mixte' => 0,
    ], $build['#content']['vactory_locator']);
    $settings = $build['#attached']['drupalSettings'];
    $this->assertSame([
      'url' => $build['#url'],
      'url_marker' => '/default-marker.png',
      'marker_height' => '40',
      'marker_width' => FALSE,
      'url_cluster' => '/cluster.png',
      'cluster_height' => FALSE,
      'cluster_width' => FALSE,
      'map_key' => 'site-key',
      'use_geolocation' => 1,
      'url_geolocation_marker' => '/geo.png',
      'map_style' => '[]',
      'lat' => '33.5',
      'lon' => '',
      'zoom' => '7',
      'isOverlayActivated' => 1,
      'isGooglePlaces' => 0,
      'isGooglePlacesMixte' => 0,
    ], $settings['vactory_locator']);
    $this->assertSame(['enabled_countries' => []], $settings['google_places']);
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
