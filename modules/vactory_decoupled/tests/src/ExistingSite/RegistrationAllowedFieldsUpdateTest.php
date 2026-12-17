<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Entity\Display\EntityFormDisplayInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests vactory_decoupled_update_10203() on a site from before the setting.
 *
 * The update keeps registrations working: it accepts the profile fields that
 * the site's registration form already shows to visitors. Called directly
 * (the update already ran on the test site); drush updb is checked by hand
 * in the pull request.
 *
 * @group vactory_decoupled
 */
class RegistrationAllowedFieldsUpdateTest extends ExistingSiteBase {

  /**
   * Field placed on the registration form.
   */
  const SHOWN = 'field_vsk_reg_shown';

  /**
   * Field kept off the registration form.
   */
  const HIDDEN = 'field_vsk_reg_hidden';

  /**
   * The settings before the test, restored in tearDown().
   *
   * @var array
   */
  protected $originalSettings;

  /**
   * The form display used for registration, before the test.
   *
   * @var array
   */
  protected $originalDisplay;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalSettings = \Drupal::config('vactory_decoupled.settings')->getRawData();
    $this->originalDisplay = $this->registerDisplay()->toArray();
    \Drupal::moduleHandler()->loadInclude('vactory_decoupled', 'install');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach ([self::SHOWN, self::HIDDEN] as $field_name) {
      FieldStorageConfig::loadByName('user', $field_name)?->delete();
    }
    $display = $this->registerDisplay();
    foreach ($this->originalDisplay['content'] ?? [] as $name => $options) {
      $display->setComponent($name, $options);
    }
    $display->save();
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->setData($this->originalSettings)
      ->save();
    parent::tearDown();
  }

  /**
   * The fields of the registration form are accepted, no other field.
   */
  public function testUpdateAcceptsRegistrationFormFields(): void {
    $this->createField(self::SHOWN);
    $this->createField(self::HIDDEN);
    $this->registerDisplay()
      ->setComponent(self::SHOWN, ['type' => 'string_textfield'])
      ->removeComponent(self::HIDDEN)
      ->save();
    $this->clearSetting();

    $message = (string) vactory_decoupled_update_10203();

    $allowed = \Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields');
    $this->assertContains(self::SHOWN, $allowed);
    $this->assertNotContains(self::HIDDEN, $allowed);
    $this->assertStringContainsString(self::SHOWN, $message);
    // Fields on the form display but hidden from visitors by a form alter
    // (password_policy) are not accepted.
    $forbidden = [
      'name', 'mail', 'pass', 'roles', 'status', 'init', 'account', 'language',
      'field_password_expiration', 'field_last_password_reset',
    ];
    $this->assertSame([], array_intersect($forbidden, $allowed), 'Only allowable fields are set.');
  }

  /**
   * An existing value is left as is.
   */
  public function testUpdateKeepsExistingValue(): void {
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->set('registration_allowed_fields', ['timezone'])
      ->save();
    vactory_decoupled_update_10203();
    $this->assertSame(['timezone'], \Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields'));
  }

  /**
   * Removes the setting, as on a site from before it.
   */
  protected function clearSetting(): void {
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->clear('registration_allowed_fields')
      ->save();
    $this->assertNull(\Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields'));
  }

  /**
   * The form display that the user registration form uses.
   */
  protected function registerDisplay(): EntityFormDisplayInterface {
    $storage = \Drupal::entityTypeManager()->getStorage('entity_form_display');
    $register = $storage->load('user.user.register');
    if ($register instanceof EntityFormDisplayInterface && $register->status()) {
      return $register;
    }
    return $storage->load('user.user.default') ?? $storage->create([
      'targetEntityType' => 'user',
      'bundle' => 'user',
      'mode' => 'default',
      'status' => TRUE,
    ]);
  }

  /**
   * Creates a text field on users.
   */
  protected function createField(string $field_name): void {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => $field_name,
    ])->save();
  }

}
