<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Core\Site\Settings;
use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;
use Drupal\vactory_core\Access\UserFieldAccess;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Fields of a user account read by visitors.
 *
 * Several profile modules (vactory_academy for the instructor of a course)
 * give "access user profiles" to anonymous users, so that a referenced
 * account can be displayed. The core then lets anyone read every custom
 * field of an account, through the rendering and through JSON:API.
 *
 * Redmine #71786.
 *
 * @group vactory_core
 */
class UserFieldAccessTest extends ExistingSiteBase {

  /**
   * Private field created for the test.
   */
  const PRIVATE_FIELD = 'field_vc_test_private';

  /**
   * Config changed by the test, restored in tearDown().
   *
   * @var array
   */
  protected $originalConfig = [];

  /**
   * Whether the anonymous role had "access user profiles" before the test.
   *
   * @var bool
   */
  protected $anonymousHadPermission;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('jsonapi')) {
      $this->markTestSkipped('JSON:API is not enabled on this site.');
    }
    FieldStorageConfig::create([
      'field_name' => self::PRIVATE_FIELD,
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => self::PRIVATE_FIELD,
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Private test field',
    ])->save();

    $anonymous = Role::load(RoleInterface::ANONYMOUS_ID);
    $this->anonymousHadPermission = $anonymous->hasPermission('access user profiles');
    $anonymous->grantPermission('access user profiles')->save();

    // The JSON:API route of the accounts may be protected by reCAPTCHA: the
    // test reads it without a reCAPTCHA token, like the replay of a test copy.
    if (\Drupal::moduleHandler()->moduleExists('vactory_decoupled')) {
      $this->originalConfig['vactory_decoupled.settings'] = \Drupal::config('vactory_decoupled.settings')->getRawData();
      \Drupal::configFactory()->getEditable('vactory_decoupled.settings')->set('routes', '')->save();
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->anonymousHadPermission !== NULL) {
      if (!$this->anonymousHadPermission) {
        Role::load(RoleInterface::ANONYMOUS_ID)->revokePermission('access user profiles')->save();
      }
      foreach ($this->originalConfig as $name => $data) {
        \Drupal::configFactory()->getEditable($name)->setData($data)->save();
      }
    }
    if ($storage = FieldStorageConfig::loadByName('user', self::PRIVATE_FIELD)) {
      $storage->delete();
    }
    parent::tearDown();
  }

  /**
   * Reads an account through JSON:API as a visitor.
   *
   * @return array
   *   The attributes of the account, or an empty array.
   */
  protected function readAsVisitor($account): array {
    $url = Url::fromRoute('jsonapi.user--user.individual', ['entity' => $account->uuid()], ['absolute' => TRUE])->toString();
    $response = \Drupal::httpClient()->get($url, [
      'headers' => ['Accept' => 'application/vnd.api+json'],
      'http_errors' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
    $data = json_decode((string) $response->getBody(), TRUE);
    return $data['data']['attributes'] ?? [];
  }

  /**
   * A visitor sees the account, but not its private fields.
   *
   * Until Redmine #71786, a visitor read every custom field of the account.
   */
  public function testVisitorDoesNotReadPrivateField(): void {
    $account = $this->createUser([], NULL, FALSE, [self::PRIVATE_FIELD => 'secret-value']);
    $attributes = $this->readAsVisitor($account);
    $this->assertSame($account->getAccountName(), $attributes['name'] ?? NULL);
    $this->assertArrayNotHasKey(self::PRIVATE_FIELD, $attributes);
  }

  /**
   * The account itself and user administrators read the private field.
   */
  public function testOwnerAndAdministratorReadPrivateField(): void {
    $account = $this->createUser([], NULL, FALSE, [self::PRIVATE_FIELD => 'secret-value']);
    $other = $this->createUser([]);
    $administrator = $this->createUser(['administer users']);
    $field = $account->get(self::PRIVATE_FIELD);

    $this->assertTrue($field->access('view', $account), 'The account reads its own field.');
    $this->assertTrue($field->access('view', $administrator), 'A user administrator reads the field.');
    $this->assertFalse($field->access('view', $other), 'Another account does not read the field.');
    $this->assertTrue($account->get('name')->access('view', $other), 'The name stays public.');
  }

  /**
   * A field added in $settings['vactory_core_public_user_fields'] is public.
   */
  public function testSettingMakesFieldPublic(): void {
    $original = Settings::getAll();
    new Settings(['vactory_core_public_user_fields' => [self::PRIVATE_FIELD]] + $original);
    drupal_static_reset(UserFieldAccess::class . '::publicFields');
    try {
      $account = $this->createUser([], NULL, FALSE, [self::PRIVATE_FIELD => 'public-value']);
      $other = $this->createUser([]);
      $this->assertTrue($account->get(self::PRIVATE_FIELD)->access('view', $other), 'A field made public in settings is read by another account.');
      $this->assertContains(self::PRIVATE_FIELD, UserFieldAccess::publicFields());
    }
    finally {
      new Settings($original);
      drupal_static_reset(UserFieldAccess::class . '::publicFields');
    }
  }

  /**
   * Without field values, the check does not refuse the field.
   *
   * A views column is checked without values (no account known yet): refusing
   * would hide the column from the account itself. Each value is checked
   * again with its account when it is rendered.
   */
  public function testCheckWithoutValuesIsNeutral(): void {
    $other = $this->createUser([]);
    $definition = \Drupal::service('entity_field.manager')
      ->getFieldDefinitions('user', 'user')[self::PRIVATE_FIELD];
    $result = UserFieldAccess::check('view', $definition, $other);
    $this->assertFalse($result->isForbidden());
  }

}
