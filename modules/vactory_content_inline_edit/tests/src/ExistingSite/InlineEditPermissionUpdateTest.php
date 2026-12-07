<?php

namespace Drupal\Tests\vactory_content_inline_edit\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\user\Entity\Role;

/**
 * Runs the post update that grants the inline edit permission.
 *
 * The update is found by the post update registry and run by the update
 * system of core, as "drush updb" does.
 *
 * Redmine #72260.
 *
 * @group vactory_content_inline_edit
 */
class InlineEditPermissionUpdateTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_content_inline_edit'];

  /**
   * Name of the post update.
   */
  private const UPDATE = 'vactory_content_inline_edit_post_update_use_permission';

  /**
   * Roles that held a former permission keep the access, others get nothing.
   */
  public function testFormerPermissionHoldersAreGranted(): void {
    // A site before the update: roles stored with the former permissions.
    $editor = $this->createStoredRole(['access content', 'edit content']);
    $manager = $this->createStoredRole(['administer site content']);
    $other = $this->createStoredRole(['access content']);

    $registry = \Drupal::service('update.post_update_registry');
    $existing = \Drupal::keyValue('post_update')->get('existing_updates', []);
    \Drupal::keyValue('post_update')->set('existing_updates', array_values(array_diff($existing, [self::UPDATE])));
    $this->assertContains(self::UPDATE, $registry->getPendingUpdateFunctions());

    require_once DRUPAL_ROOT . '/core/includes/update.inc';
    $context = ['sandbox' => []];
    update_invoke_post_update(self::UPDATE, $context);
    $this->assertNotContains(self::UPDATE, $registry->getPendingUpdateFunctions());

    $this->assertTrue(Role::load($editor)->hasPermission('use vactory content inline edit'));
    $this->assertTrue(Role::load($manager)->hasPermission('use vactory content inline edit'));
    $this->assertFalse(Role::load($other)->hasPermission('use vactory content inline edit'));
  }

  /**
   * Creates a role whose permissions are stored as they are.
   *
   * The former permissions were never declared: a role saved today loses
   * them, a role saved before kept them in its config.
   */
  private function createStoredRole(array $permissions): string {
    $role = Role::create([
      'id' => strtolower($this->randomMachineName()),
      'label' => 'Inline edit update test',
    ]);
    $role->save();
    $this->markEntityForCleanup($role);
    \Drupal::configFactory()->getEditable('user.role.' . $role->id())
      ->set('permissions', $permissions)
      ->save();
    return $role->id();
  }

}
