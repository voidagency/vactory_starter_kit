<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Session\AccountSwitcherInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * The live mode markers carry the cacheability of what they depend on.
 *
 * The markers depend on the decoupled_edit_live_mode setting and on the
 * "edit content live mode" permission. Their cacheability must hold the
 * "config:vactory_dynamic_field.settings" tag and the "user.permissions"
 * context, else a response keeps stale markers after the setting changes
 * (Redmine #73228).
 *
 * @group vactory_decoupled
 */
class EditLiveModeCacheabilityTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
  ];

  /**
   * An editor allowed to edit content in live mode.
   *
   * @var \Drupal\user\UserInterface
   */
  protected $editor;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->editor = $this->createUser(['edit content live mode']);
  }

  /**
   * Widget data with a text extra field, as stored by the editor.
   */
  protected function widgetData(): array {
    return [
      'widget_id' => 'vactory_decoupled_webform:webform',
      'widget_data' => json_encode([
        'extra_field' => [
          'title' => 'Form title',
        ],
        0 => ['_weight' => 1, 'webform' => []],
      ]),
    ];
  }

  /**
   * CheckAccess() reports what its answer depends on.
   */
  public function testCheckAccessAddsCacheability(): void {
    \Drupal::service(AccountSwitcherInterface::class)
      ->switchTo($this->editor);
    $cacheability = new CacheableMetadata();
    try {
      $this->configFactory->getEditable('vactory_dynamic_field.settings')
        ->set('decoupled_edit_live_mode', 1)->save();
      $allowed = \Drupal::service('vactory_decoupled.edit_live_mode_helper')
        ->checkAccess($cacheability);
    }
    finally {
      \Drupal::service(AccountSwitcherInterface::class)->switchBack();
      $this->configFactory->getEditable('vactory_dynamic_field.settings')
        ->set('decoupled_edit_live_mode', 0)->save();
    }
    $this->assertTrue($allowed);
    $this->assertContains('config:vactory_dynamic_field.settings', $cacheability->getCacheTags());
    $this->assertContains('user.permissions', $cacheability->getCacheContexts());
  }

  /**
   * The dynamic field value and its cacheability follow the setting.
   *
   * Toggling the setting then processing again, without any cache clear,
   * changes the markers and keeps the cacheability up to date.
   */
  public function testManagerFollowsSettingWithoutCacheClear(): void {
    $accountSwitcher = \Drupal::service(AccountSwitcherInterface::class);
    $manager = \Drupal::service('vactory_decoupled.dynamic_field_manager');
    $accountSwitcher->switchTo($this->editor);
    try {
      $this->configFactory->getEditable('vactory_dynamic_field.settings')
        ->set('decoupled_edit_live_mode', 1)->save();
      $result = $manager->process($this->widgetData(), new CacheableMetadata());
      $content = json_decode($result['data']['widget_data'], TRUE);
      $this->assertStringContainsString('{LiveMode', $content['extra_field']['title']);
      $this->assertContains('config:vactory_dynamic_field.settings', $result['cacheability']->getCacheTags());
      $this->assertContains('user.permissions', $result['cacheability']->getCacheContexts());

      // Setting off: no marker on the next read, no cache clear.
      $this->configFactory->getEditable('vactory_dynamic_field.settings')
        ->set('decoupled_edit_live_mode', 0)->save();
      $result = $manager->process($this->widgetData(), new CacheableMetadata());
      $content = json_decode($result['data']['widget_data'], TRUE);
      $this->assertStringNotContainsString('{LiveMode', $content['extra_field']['title']);
      $this->assertContains('config:vactory_dynamic_field.settings', $result['cacheability']->getCacheTags());
      $this->assertContains('user.permissions', $result['cacheability']->getCacheContexts());
    }
    finally {
      $accountSwitcher->switchBack();
      $this->configFactory->getEditable('vactory_dynamic_field.settings')
        ->set('decoupled_edit_live_mode', 0)->save();
    }
  }

}
