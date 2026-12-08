<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Update 10403 of the profile, run by drush updb before the core post updates.
 *
 * Before July 2023 the profile listed node_syndicate_block in
 * block_list_override.settings:system_match. In Drupal 11 core still marks
 * the removed definition as hidden from the block UI: a definition without
 * class is left, and a placed Syndicate block makes the post update
 * block_post_update_set_menu_block_depth_to_null_if_zero fail.
 *
 * Redmine #72272.
 *
 * @group vactory_core
 */
class SyndicateBlockUpdateTest extends VactoryExistingSiteBase {

  /**
   * Update number under test.
   */
  private const UPDATE = 10403;

  /**
   * Post update of core that loads the plugin of every placed block.
   */
  private const POST_UPDATE = 'block_post_update_set_menu_block_depth_to_null_if_zero';

  /**
   * Placed Syndicate block, written as stored config.
   */
  private const BLOCK = 'block.block.vactory_test_syndicate_72272';

  /**
   * Original block_list_override settings, restored after the test.
   *
   * @var array
   */
  private array $originalSettings;

  /**
   * Installed schema version of the profile before the test.
   *
   * @var int
   */
  private int $originalVersion;

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if (isset($this->originalVersion)) {
      $config_factory = \Drupal::configFactory();
      $config_factory->getEditable('block_list_override.settings')->setData($this->originalSettings)->save();
      $config_factory->getEditable(self::BLOCK)->delete();
      \Drupal::service('plugin.manager.block')->clearCachedDefinitions();
      \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_starter_kit', $this->originalVersion);
    }
    parent::tearDown();
  }

  /**
   * With the inherited list and a placed Syndicate block, drush updb passes.
   */
  public function testUpdbPassesWithInheritedSyndicateOverride(): void {
    $this->assertTrue(\Drupal::moduleHandler()->moduleExists('block_list_override'), 'block_list_override is enabled by the profile.');
    $config_factory = \Drupal::configFactory();
    $registry = \Drupal::service('update.update_hook_registry');
    $this->originalVersion = $registry->getInstalledVersion('vactory_starter_kit');
    $this->originalSettings = $config_factory->get('block_list_override.settings')->getRawData();

    // A site installed with the profile before July 2023: the list hides
    // node_syndicate_block, and a Syndicate block is placed in the theme.
    $match = "entity_view:node\r\ndevel_switch_user\r\nnode_syndicate_block\r\nsystem_powered_by_block";
    $config_factory->getEditable('block_list_override.settings')
      ->set('system_match', $match)
      ->set('system_negate', FALSE)
      ->save();
    $config_factory->getEditable(self::BLOCK)->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'dependencies' => ['module' => ['node'], 'theme' => ['vactory']],
      'id' => 'vactory_test_syndicate_72272',
      'theme' => 'vactory',
      'region' => 'top',
      'weight' => 0,
      'provider' => NULL,
      'plugin' => 'node_syndicate_block',
      'settings' => [
        'id' => 'node_syndicate_block',
        'label' => 'RSS feed',
        'label_display' => '0',
        'provider' => 'node',
      ],
      'visibility' => [],
    ])->save();
    \Drupal::service('plugin.manager.block')->clearCachedDefinitions();
    $registry->setInstalledVersion('vactory_starter_kit', self::UPDATE - 1);
    $post_updates = \Drupal::keyValue('post_update');
    $post_updates->set('existing_updates', array_values(array_diff($post_updates->get('existing_updates', []), [self::POST_UPDATE])));

    $this->drush('updb -y');

    $config_factory->reset('block_list_override.settings');
    $this->assertSame("entity_view:node\r\ndevel_switch_user\r\nsystem_powered_by_block", $config_factory->get('block_list_override.settings')->get('system_match'), 'Only node_syndicate_block left the list.');
    $this->assertGreaterThanOrEqual(self::UPDATE, (int) $registry->getInstalledVersion('vactory_starter_kit'));
    $this->assertNotContains(self::POST_UPDATE, \Drupal::service('update.post_update_registry')->getPendingUpdateFunctions(), 'The core post update ran.');

    // Run again, nothing changes. An allow list (system_negate) is left as is:
    // there, the line keeps the Syndicate block.
    \Drupal::moduleHandler()->loadInclude('vactory_starter_kit', 'install');
    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10403());
    $config_factory->getEditable('block_list_override.settings')->set('system_match', $match)->set('system_negate', TRUE)->save();
    $this->assertSame('Nothing to do.', (string) vactory_starter_kit_update_10403());
    $this->assertSame($match, $config_factory->get('block_list_override.settings')->get('system_match'));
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
