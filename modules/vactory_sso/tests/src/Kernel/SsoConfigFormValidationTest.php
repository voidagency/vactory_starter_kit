<?php

namespace Drupal\Tests\vactory_sso\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_sso\Form\VactorySSOConfigForm;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The mapping form refuses a user field that does not exist.
 *
 * Until 3.4.1, any name was saved; a wrong name was only ignored, and logged,
 * when a user logged in through the identity provider (Redmine #73038).
 *
 * @group vactory_sso
 */
#[RunTestsInSeparateProcesses]
class SsoConfigFormValidationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'oauth_login_oauth2',
    'vactory_sso',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The module lives in the profile: its config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installConfig(['vactory_sso']);
    $this->config('vactory_sso.settings')
      ->set('max_attr_count', 3)
      ->set('vactory_sso_drupal_user_attr_1', 'timezone')
      ->set('vactory_sso_keycloak_user_attr_1', 'attributes.timezone')
      ->save();
  }

  /**
   * Submits the form with the given values; returns its errors.
   */
  private function submit(array $values): array {
    $form_state = (new FormState())->setValues($values);
    $this->container->get('form_builder')->submitForm(VactorySSOConfigForm::class, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * A field of the user entity is saved.
   */
  public function testExistingFieldsSaved(): void {
    $errors = $this->submit([
      'vactory_sso_drupal_user_attr_1' => 'init',
      'vactory_sso_keycloak_user_attr_1' => 'email',
      'vactory_sso_drupal_user_attr_2' => 'mail',
      'vactory_sso_keycloak_user_attr_2' => 'email',
      'vactory_sso_drupal_user_attr_3' => 'timezone',
      'vactory_sso_keycloak_user_attr_3' => 'zoneinfo',
    ]);
    $this->assertSame([], $errors);
    $config = $this->config('vactory_sso.settings');
    $this->assertSame('init', $config->get('vactory_sso_drupal_user_attr_1'));
    $this->assertSame('mail', $config->get('vactory_sso_drupal_user_attr_2'));
    $this->assertSame('timezone', $config->get('vactory_sso_drupal_user_attr_3'));
  }

  /**
   * An unknown field is refused, and nothing is saved.
   */
  public function testUnknownFieldRefused(): void {
    $errors = $this->submit([
      'vactory_sso_drupal_user_attr_1' => 'init',
      'vactory_sso_keycloak_user_attr_1' => 'email',
      'vactory_sso_drupal_user_attr_2' => 'field_does_not_exist',
      'vactory_sso_keycloak_user_attr_2' => 'given_name',
      'vactory_sso_drupal_user_attr_3' => ' timezone',
      'vactory_sso_keycloak_user_attr_3' => 'zoneinfo',
    ]);
    $this->assertSame([
      'vactory_sso_drupal_user_attr_2' => 'The user entity has no field <em class="placeholder">field_does_not_exist</em>.',
      'vactory_sso_drupal_user_attr_3' => 'The user entity has no field <em class="placeholder"> timezone</em>.',
    ], $errors);
    // The previous mapping is kept.
    $this->assertSame('timezone', $this->config('vactory_sso.settings')->get('vactory_sso_drupal_user_attr_1'));
  }

  /**
   * Fields that identify the account or decide its access are refused.
   *
   * The e-mail address stays mappable (testExistingFieldsSaved()); Redmine
   * #73038.
   */
  #[DataProvider('providerProtectedFields')]
  public function testProtectedFieldRefused(string $field): void {
    $errors = $this->submit([
      'vactory_sso_drupal_user_attr_1' => 'init',
      'vactory_sso_keycloak_user_attr_1' => 'email',
      'vactory_sso_drupal_user_attr_2' => $field,
      'vactory_sso_keycloak_user_attr_2' => 'claim',
      'vactory_sso_drupal_user_attr_3' => '',
      'vactory_sso_keycloak_user_attr_3' => '',
    ]);
    $this->assertSame([
      'vactory_sso_drupal_user_attr_2' => 'The user field <em class="placeholder">' . $field . '</em> cannot be filled from the identity provider.',
    ], $errors);
    $this->assertSame('timezone', $this->config('vactory_sso.settings')->get('vactory_sso_drupal_user_attr_1'));
  }

  /**
   * Protected user fields.
   */
  public static function providerProtectedFields(): array {
    $fields = ['uid', 'uuid', 'name', 'pass', 'roles', 'status'];
    return array_combine($fields, array_map(fn($field) => [$field], $fields));
  }

}
