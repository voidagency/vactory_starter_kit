<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Settings page of menu_manipulator, a module installed by the profile.
 *
 * Its form called the ConfigFormBase constructor without the typed config
 * manager, required since Drupal 11: the page answered 500
 * (ArgumentCountError). Patch of the profile, drupal.org #3534366
 * (Redmine #72454).
 *
 * @group vactory_core
 */
class MenuManipulatorSettingsFormTest extends ExistingSiteBase {

  /**
   * Path of the settings page.
   */
  private const PATH = '/admin/config/user-interface/menu-manipulator';

  /**
   * The settings before the test.
   *
   * @var array|null
   */
  private ?array $originalSettings = NULL;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('menu_manipulator')) {
      $this->markTestSkipped('menu_manipulator is installed by the profile.');
    }
    $this->originalSettings = \Drupal::config('menu_manipulator.settings')->getRawData();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalSettings !== NULL) {
      \Drupal::configFactory()->getEditable('menu_manipulator.settings')
        ->setData($this->originalSettings)
        ->save();
    }
    parent::tearDown();
  }

  /**
   * An administrator opens the settings page and saves it.
   */
  public function testSettingsPageOpensAndSaves(): void {
    $account = $this->createUser([], NULL, TRUE);
    // drupalLogin() needs the login form, not served on a decoupled site.
    $this->drupalGet(user_pass_reset_url($account) . '/login');

    $this->drupalGet(self::PATH);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('preprocess_menus_icon');

    $icons = "facebook|Facebook\nlinkedin|LinkedIn";
    // The button by its id: its label depends on the language of the site.
    $this->submitForm(['menu_link_icon_list' => $icons], 'edit-submit');
    $this->assertSession()->statusCodeEquals(200);

    \Drupal::configFactory()->reset('menu_manipulator.settings');
    $saved = \Drupal::config('menu_manipulator.settings')->get('menu_link_icon_list');
    $this->assertSame($icons, str_replace("\r\n", "\n", (string) $saved));
  }

}
