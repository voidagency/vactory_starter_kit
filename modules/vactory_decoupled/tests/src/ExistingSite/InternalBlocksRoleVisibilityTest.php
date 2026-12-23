<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\block\Entity\Block;
use Drupal\block_content\Entity\BlockContent;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\MenusEndpointTrait;
use Drupal\user\Entity\Role;

/**
 * Blocks shown to a role, in the internal_blocks of a node (Redmine #72850).
 *
 * Two roles with the same permissions: the "user.permissions" cache context
 * does not tell their members apart. A block placed for one of them must not
 * be served, from a cache, to a member of the other one.
 *
 * @group vactory_decoupled
 */
class InternalBlocksRoleVisibilityTest extends VactoryExistingSiteBase {

  use MenusEndpointTrait;

  /**
   * Id of the block placed by the test.
   */
  protected string $blockId;

  /**
   * Page read by the users.
   */
  protected NodeInterface $node;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $suffix = strtolower($this->randomMachineName(6));
    foreach (['shown', 'other'] as $name) {
      $role = Role::create(['id' => "vsk_{$name}_{$suffix}", 'label' => "VSK $name $suffix"]);
      $role->save();
      $this->markEntityForCleanup($role);
    }

    $block_content = BlockContent::create([
      'type' => 'vactory_block_component',
      'info' => 'Role visibility ' . $suffix,
    ]);
    $block_content->save();
    $this->markEntityForCleanup($block_content);

    $theme = \Drupal::config('system.theme')->get('default');
    $regions = array_keys(\Drupal::service('extension.list.theme')->getExtensionInfo($theme)['regions']);
    $this->blockId = 'vsk_role_' . $suffix;
    $block = Block::create([
      'id' => $this->blockId,
      'theme' => $theme,
      'region' => reset($regions),
      'plugin' => 'block_content:' . $block_content->uuid(),
      'settings' => ['label' => 'Role block', 'label_display' => '0'],
      'visibility' => [
        'user_role' => [
          'id' => 'user_role',
          'roles' => ["vsk_shown_$suffix" => "vsk_shown_$suffix"],
          'negate' => FALSE,
          'context_mapping' => ['user' => '@user.current_user_context:current_user'],
        ],
      ],
    ]);
    $block->save();
    $this->markEntityForCleanup($block);

    $this->node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Role visibility ' . $suffix,
      'status' => 1,
      'moderation_state' => 'published',
    ]);
  }

  /**
   * The block of a role is not served to the other role from the cache.
   */
  public function testRoleBlockNotSharedWithOtherRole(): void {
    $suffix = substr($this->blockId, strlen('vsk_role_'));
    $shown = $this->createUser([], NULL, FALSE, ['roles' => ["vsk_shown_$suffix"]]);
    $other = $this->createUser([], NULL, FALSE, ['roles' => ["vsk_other_$suffix"]]);

    $this->assertTrue($this->seesBlock($shown), 'The member of the role sees the block.');
    $this->assertFalse($this->seesBlock($other), 'The member of another role does not see the block.');
    // Reversed order: the response of the other role is cached first. Another
    // member of the role (a one-time link logs a user in once).
    $another = $this->createUser([], NULL, FALSE, ['roles' => ["vsk_shown_$suffix"]]);
    $this->assertTrue($this->seesBlock($another), 'Another member of the role still sees the block.');
  }

  /**
   * Whether the block of the test is in the internal_blocks read by a user.
   */
  private function seesBlock(AccountInterface $account): bool {
    // A new browser session per user, logged in by a one-time link.
    $this->getSession()->reset();
    $this->loggedInUser = FALSE;
    $this->loginAs($account);
    $json = $this->fetchNodeJsonApi($this->node, $this->node->language()->getId());
    $ids = array_column($json['data']['attributes']['internal_blocks'] ?? [], 'id');
    return in_array($this->blockId, $ids, TRUE);
  }

}
