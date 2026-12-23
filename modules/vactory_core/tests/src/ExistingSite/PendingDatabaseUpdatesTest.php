<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\user\Entity\Role;
use Drupal\vactory_core\PendingDatabaseUpdates;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Blocking message in the back office while database updates are pending.
 *
 * The test makes an update pending (schema version of vactory_core moved
 * back, or a post update marked as not run), checks the pages, then restores
 * the exact previous state.
 *
 * Redmine #71720.
 *
 * @group vactory_core
 */
class PendingDatabaseUpdatesTest extends ExistingSiteBase {

  /**
   * Installed schema version of vactory_core before the test.
   *
   * @var int|null
   */
  protected $originalSchema;

  /**
   * Post updates marked as run before the test.
   *
   * @var array|null
   */
  protected $originalPostUpdates;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalSchema = (int) \Drupal::service('update.update_hook_registry')->getInstalledVersion('vactory_core');
    $this->originalPostUpdates = \Drupal::keyValue('post_update')->get('existing_updates', []);
    $this->pendingUpdates()->reset();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalSchema !== NULL) {
      \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_core', $this->originalSchema);
      \Drupal::keyValue('post_update')->set('existing_updates', $this->originalPostUpdates);
      $this->pendingUpdates()->reset();
    }
    parent::tearDown();
  }

  /**
   * The pending database updates service.
   *
   * @return \Drupal\vactory_core\PendingDatabaseUpdates
   *   The service.
   */
  protected function pendingUpdates() {
    return \Drupal::service('vactory_core.pending_database_updates');
  }

  /**
   * Makes the last update of vactory_core pending.
   */
  protected function makeUpdatePending(): void {
    \Drupal::service('update.update_hook_registry')->setInstalledVersion('vactory_core', $this->versionBeforeLastUpdate());
    $this->pendingUpdates()->reset();
  }

  /**
   * Schema version just before the last declared update of vactory_core.
   *
   * Setting it leaves exactly one update pending, whatever the number of the
   * last update.
   */
  protected function versionBeforeLastUpdate(): int {
    $versions = \Drupal::service('update.update_hook_registry')->getAvailableUpdates('vactory_core');
    sort($versions);
    $last = (int) array_pop($versions);
    return $versions ? (int) array_pop($versions) : $last - 1;
  }

  /**
   * Up to date: no message.
   */
  public function testNoMessageWhenUpToDate(): void {
    $this->assertSame([], $this->pendingUpdates()->byModule());
    // The result expires: a deployment without "drush cr" is seen later.
    $cached = \Drupal::cache()->get(PendingDatabaseUpdates::CACHE_ID);
    $this->assertNotSame(CacheBackendInterface::CACHE_PERMANENT, (int) $cached->expire);
    $this->assertLessThanOrEqual(time() + PendingDatabaseUpdates::MAX_AGE, (int) $cached->expire);
    $this->drupalLogin($this->createUser([
      'access content overview',
      'view pending database updates',
    ]));
    $this->drupalGet('/admin/content');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '#vactory-pending-updates');
  }

  /**
   * A pending update blocks the back office for an allowed account only.
   */
  public function testPendingUpdateBlocksAllowedAccount(): void {
    $this->makeUpdatePending();
    $this->assertSame(1, $this->pendingUpdates()->byModule()['vactory_core'] ?? NULL);

    $this->drupalLogin($this->createUser([
      'access content overview',
      'view pending database updates',
    ]));
    $this->drupalGet('/admin/content');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementExists('css', '#vactory-pending-updates');
    $this->assertSession()->elementTextContains('css', '#vactory-pending-updates', 'vactory_core (1)');
    // Also sent to the script, for themes that do not print page_top.
    $this->assertSession()->responseContains('vactoryPendingDatabaseUpdates');
    // The status report stays reachable without the message.
    $this->drupalGet('/admin/reports/status');
    $this->assertSession()->elementNotExists('css', '#vactory-pending-updates');
    // The update page stays reachable, to run the updates without Drush.
    $this->drupalGet('/update.php/selection');
    $this->assertSession()->elementNotExists('css', '#vactory-pending-updates');
    $this->assertSession()->responseNotContains('vactoryPendingDatabaseUpdates');

    $this->drupalLogin($this->createUser(['access content overview']));
    $this->drupalGet('/admin/content');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->elementNotExists('css', '#vactory-pending-updates');
  }

  /**
   * The front pages are not blocked.
   */
  public function testFrontIsNotBlocked(): void {
    $this->makeUpdatePending();
    $this->drupalLogin($this->createUser(['view pending database updates']));
    $this->drupalGet('/user');
    $this->assertSession()->elementNotExists('css', '#vactory-pending-updates');
  }

  /**
   * A pending post update alone also counts.
   */
  public function testPendingPostUpdateCounts(): void {
    $run = $this->originalPostUpdates;
    if (!$run) {
      $this->markTestSkipped('No post update has run on this site.');
    }
    $removed = array_pop($run);
    \Drupal::keyValue('post_update')->set('existing_updates', $run);
    $this->pendingUpdates()->reset();
    $module = strstr($removed, '_post_update_', TRUE);
    $this->assertGreaterThanOrEqual(1, $this->pendingUpdates()->byModule()[$module] ?? 0, "Post update $removed is pending.");
  }

  /**
   * The update gives the permission to the webmaster role.
   */
  public function testUpdateGrantsWebmaster(): void {
    $role = Role::load('webmaster');
    if (!$role) {
      $this->markTestSkipped('No webmaster role on this site.');
    }
    $had = $role->hasPermission('view pending database updates');
    $role->revokePermission('view pending database updates')->save();
    $registry = \Drupal::service('update.update_hook_registry');
    try {
      // The core finds the update pending, as drush updatedb does.
      $registry->setInstalledVersion('vactory_core', 10001);
      require_once DRUPAL_ROOT . '/core/includes/update.inc';
      drupal_load_updates();
      $pending = update_get_update_list()['vactory_core']['pending'] ?? [];
      $this->assertArrayHasKey(10002, $pending, 'Update 10002 of vactory_core is pending for the core.');
      vactory_core_update_10002();
      $this->assertTrue(Role::load('webmaster')->hasPermission('view pending database updates'));
    }
    finally {
      $registry->setInstalledVersion('vactory_core', $this->originalSchema);
      if (!$had) {
        Role::load('webmaster')->revokePermission('view pending database updates')->save();
      }
    }
  }

  /**
   * The front keeps its own cache metadata, even with a pending update.
   */
  public function testFrontCacheMetadataUntouched(): void {
    $this->makeUpdatePending();
    $this->drupalGet('<front>');
    $tags = (string) $this->getSession()->getResponseHeader('X-Drupal-Cache-Tags');
    if ($tags === '') {
      $this->markTestSkipped('Cacheability headers are not exposed on this site (http.response.debug_cacheability_headers).');
    }
    $this->assertStringNotContainsString(PendingDatabaseUpdates::CACHE_TAG, $tags);
    $this->assertNotSame((string) PendingDatabaseUpdates::MAX_AGE, (string) $this->getSession()->getResponseHeader('X-Drupal-Cache-Max-Age'));
  }

}
