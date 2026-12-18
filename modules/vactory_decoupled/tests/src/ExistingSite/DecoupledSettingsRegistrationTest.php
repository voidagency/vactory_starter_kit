<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\user\Entity\Role;
use Drupal\vactory_decoupled\Form\DecoupledSettingsForm;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Tests the "Registration" tab of the decoupled settings form.
 *
 * @coversDefaultClass \Drupal\vactory_decoupled\Form\DecoupledSettingsForm
 * @group vactory_decoupled
 */
class DecoupledSettingsRegistrationTest extends ExistingSiteBase {

  /**
   * The settings before the test, restored in tearDown().
   *
   * @var array
   */
  protected $originalSettings;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->originalSettings = \Drupal::config('vactory_decoupled.settings')->getRawData();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->setData($this->originalSettings)
      ->save();
    parent::tearDown();
  }

  /**
   * Builds the form as the given account.
   */
  protected function buildFormAs($account): array {
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($account);
    try {
      $form_object = \Drupal::classResolver(DecoupledSettingsForm::class);
      return \Drupal::formBuilder()->getForm($form_object);
    }
    finally {
      $switcher->switchBack();
    }
  }

  /**
   * The tab is hidden without "administer permissions".
   *
   * @covers ::buildForm
   */
  public function testHiddenWithoutAdministerPermissions(): void {
    $role = $this->createRole(['administer site configuration']);
    $user = $this->createUser();
    $user->addRole($role);
    $user->save();
    $form = $this->buildFormAs($user);
    $this->assertFalse($form['registration']['#access']);
  }

  /**
   * Only grantable roles are offered, and the choice is saved.
   *
   * @covers ::buildForm
   * @covers ::submitForm
   */
  public function testOptionsAndSubmit(): void {
    $member = $this->createRole([]);
    $admin = $this->createUser([], NULL, TRUE);
    $form = $this->buildFormAs($admin);
    $this->assertTrue($form['registration']['#access']);
    $options = array_keys($form['registration']['registration_default_roles']['#options']);
    $this->assertContains($member, $options);
    foreach (Role::loadMultiple() as $id => $role) {
      if ($role->isAdmin() || in_array($id, ['anonymous', 'authenticated'], TRUE)) {
        $this->assertNotContains($id, $options, "Role $id must not be offered.");
      }
    }

    // Submit as the admin, keeping the current values. The submit handler is
    // called directly: it flushes all caches, and a module may then set a
    // batch, which the form builder cannot run outside a web request.
    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($admin);
    try {
      $config = \Drupal::config('vactory_decoupled.settings');
      $form_state = (new FormState())->setValues([
        'routes' => $config->get('routes'),
        'cache_excluded_types' => $config->get('cache_excluded_types') ?? [],
        'auth_roles_excluded' => $config->get('auth_roles_excluded') ?? [],
        'iframe_paths' => $config->get('iframe_excluded_paths'),
        'registration_default_roles' => [$member => $member],
      ]);
      $form_object = \Drupal::classResolver(DecoupledSettingsForm::class);
      $build_state = new FormState();
      $built = \Drupal::formBuilder()->buildForm($form_object, $build_state);
      $form_object->submitForm($built, $form_state);
    }
    finally {
      $switcher->switchBack();
      $batch = &batch_get();
      $batch = [];
    }
    $this->assertSame([$member], \Drupal::config('vactory_decoupled.settings')->get('registration_default_roles'));
    $this->markEntityForCleanup(Role::load($member));
  }

  /**
   * Only profile fields are offered for registration, and the choice is saved.
   *
   * @covers ::buildForm
   * @covers ::submitForm
   */
  public function testAllowedFieldsOptionsAndSubmit(): void {
    $admin = $this->createUser([], NULL, TRUE);
    $form = $this->buildFormAs($admin);
    $options = array_keys($form['registration']['registration_allowed_fields']['#options']);
    $this->assertContains('timezone', $options);
    $this->assertContains('preferred_langcode', $options);
    $never = [
      'uid', 'uuid', 'name', 'mail', 'pass', 'init', 'roles', 'status',
      'langcode', 'preferred_admin_langcode', 'access', 'login', 'created',
      'changed', 'default_langcode',
    ];
    foreach ($never as $field_name) {
      $this->assertNotContains($field_name, $options, "Field $field_name must not be offered.");
    }
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('user', 'user');
    foreach ($definitions as $field_name => $definition) {
      if (!$definition->getFieldStorageDefinition()->isBaseField()) {
        $this->assertContains($field_name, $options, "Configurable field $field_name is offered.");
      }
    }

    $switcher = \Drupal::service('account_switcher');
    $switcher->switchTo($admin);
    try {
      $config = \Drupal::config('vactory_decoupled.settings');
      $form_state = (new FormState())->setValues([
        'routes' => $config->get('routes'),
        'cache_excluded_types' => $config->get('cache_excluded_types') ?? [],
        'auth_roles_excluded' => $config->get('auth_roles_excluded') ?? [],
        'iframe_paths' => $config->get('iframe_excluded_paths'),
        'registration_default_roles' => [],
        'registration_allowed_fields' => ['timezone' => 'timezone', 'preferred_langcode' => 0],
      ]);
      $form_object = \Drupal::classResolver(DecoupledSettingsForm::class);
      $build_state = new FormState();
      $built = \Drupal::formBuilder()->buildForm($form_object, $build_state);
      $form_object->submitForm($built, $form_state);
    }
    finally {
      $switcher->switchBack();
      $batch = &batch_get();
      $batch = [];
    }
    $this->assertSame(['timezone'], \Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields'));
  }

}
