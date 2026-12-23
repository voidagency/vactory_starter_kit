<?php

namespace Drupal\Tests\vactory_user\ExistingSite;

use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Post update of vactory_user, run by drush updb: login by e-mail or username.
 *
 * A site updated to email_registration 2.x has "login_with_username" off (its
 * default); drush updb turns it on. Run again, it changes nothing. Redmine
 * #72633.
 *
 * @group vactory_user
 */
class LoginWithUsernamePostUpdateTest extends ExistingSiteBase {

  /**
   * Post update under test.
   */
  private const POST_UPDATE = 'vactory_user_post_update_login_with_email_or_username';

  /**
   * Setting before the test, restored afterwards.
   *
   * @var mixed
   */
  private $originalSetting;

  /**
   * Post updates marked as run before the test.
   *
   * @var array|null
   */
  private ?array $originalPostUpdates = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $module_handler = \Drupal::moduleHandler();
    if (!$module_handler->moduleExists('email_registration') || $module_handler->moduleExists('email_registration_username')) {
      $this->markTestSkipped('email_registration without email_registration_username (profile install).');
    }
    $this->originalSetting = \Drupal::config('email_registration.settings')->get('login_with_username');
    $this->originalPostUpdates = \Drupal::keyValue('post_update')->get('existing_updates', []);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalPostUpdates !== NULL) {
      \Drupal::keyValue('post_update')->set('existing_updates', $this->originalPostUpdates);
      $this->setSetting($this->originalSetting);
    }
    parent::tearDown();
  }

  /**
   * Setting off: drush updb turns it on; run again, nothing changes.
   */
  public function testPostUpdateTurnsLoginWithUsernameOn(): void {
    // A site updated to email_registration 2.x, before the post update.
    $this->setSetting(FALSE);
    $this->markPending();

    $output = $this->drush('updb -y');
    $this->assertStringContainsString(self::POST_UPDATE, $output);
    $this->assertStringContainsString('set to TRUE', $output);
    $this->assertTrue($this->setting());
    $this->assertContains(self::POST_UPDATE, \Drupal::keyValue('post_update')->get('existing_updates', []));

    // Run again: the setting is already on.
    $this->markPending();
    $output = $this->drush('updb -y');
    $this->assertStringContainsString('already TRUE: nothing to do', $output);
    $this->assertTrue($this->setting());
  }

  /**
   * Marks the post update as not run.
   */
  private function markPending(): void {
    $existing = \Drupal::keyValue('post_update')->get('existing_updates', []);
    \Drupal::keyValue('post_update')->set('existing_updates', array_values(array_diff($existing, [self::POST_UPDATE])));
  }

  /**
   * Value of the setting, read from the database.
   */
  private function setting(): mixed {
    \Drupal::configFactory()->reset('email_registration.settings');
    return \Drupal::config('email_registration.settings')->get('login_with_username');
  }

  /**
   * Saves the setting.
   */
  private function setSetting($value): void {
    \Drupal::configFactory()->getEditable('email_registration.settings')
      ->set('login_with_username', $value)
      ->save();
  }

  /**
   * Runs a drush command on the site and returns its output.
   */
  private function drush(string $command): string {
    $candidates = [
      DRUPAL_ROOT . '/vendor/bin/drush',
      dirname(DRUPAL_ROOT) . '/vendor/bin/drush',
    ];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' ' . $command . ' 2>&1', $output, $code);
    $output = implode("\n", $output);
    $this->assertSame(0, $code, $output);
    return $output;
  }

}
