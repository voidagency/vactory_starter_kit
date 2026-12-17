<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Core\Url;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Psr\Http\Message\ResponseInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * Fields that an anonymous JSON:API registration sets on the new account.
 *
 * Goes through the real route (POST /api/user/register), as an anonymous
 * visitor.
 *
 * @group vactory_decoupled
 */
class UserRegistrationFieldsTest extends ExistingSiteBase {

  /**
   * Custom user field created by the tests that need one.
   */
  const CUSTOM_FIELD = 'field_vsk_reg_probe';

  /**
   * Original "user.settings:register" value, when it was changed.
   *
   * @var string|null
   */
  protected $originalRegister;

  /**
   * Original "vactory_decoupled.settings" data.
   *
   * @var array
   */
  protected $originalSettings;

  /**
   * Name of the account registered by the test.
   *
   * @var string
   */
  protected $name;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->name = 'reg_fields_' . strtolower($this->randomMachineName(8));
    $config = \Drupal::configFactory()->getEditable('user.settings');
    if ($config->get('register') === UserInterface::REGISTER_ADMINISTRATORS_ONLY) {
      $this->originalRegister = $config->get('register');
      $config->set('register', UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL)->save();
    }
    $this->originalSettings = \Drupal::config('vactory_decoupled.settings')->getRawData();
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->set('registration_default_roles', [])
      ->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    // Delete the account even if an assertion failed before it was marked.
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache();
    foreach ($storage->loadByProperties(['name' => $this->name]) as $account) {
      $account->delete();
    }
    FieldStorageConfig::loadByName('user', self::CUSTOM_FIELD)?->delete();
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->setData($this->originalSettings)
      ->save();
    if ($this->originalRegister !== NULL) {
      \Drupal::configFactory()->getEditable('user.settings')
        ->set('register', $this->originalRegister)->save();
    }
    parent::tearDown();
  }

  /**
   * Fields of the account, other than name, mail and pass, and a test value.
   *
   * @return array
   *   Public field name, value sent (NULL: a new UUID), and the getter that
   *   reads it back.
   */
  public static function sensitiveFields(): array {
    return [
      'init' => ['init', 'other@example.org', 'getInitialEmail'],
      'uuid' => ['uuid', NULL, 'uuid'],
      'langcode' => ['langcode', 'ar', 'langcodeOf'],
      'preferred_langcode' => ['preferred_langcode', 'ar', 'getPreferredLangcode'],
      'preferred_admin_langcode' => ['preferred_admin_langcode', 'ar', 'getPreferredAdminLangcode'],
      'access' => ['access', 1234567, 'getLastAccessedTime'],
      'login' => ['login', 1234567, 'getLastLoginTime'],
      'timezone' => ['timezone', 'Asia/Tokyo', 'getTimeZone'],
    ];
  }

  /**
   * Characterization: each field sent is stored on the new account.
   *
   * @dataProvider sensitiveFields
   */
  public function testSensitiveFieldIsTakenFromPayload(string $field, $value, string $getter): void {
    $value ??= \Drupal::service('uuid')->generate();
    $response = $this->register([$field => $value]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $account = $this->loadAccount();
    $stored = $getter === 'langcodeOf' ? $account->language()->getId() : $account->{$getter}();
    $this->assertEquals($value, $stored);
  }

  /**
   * Characterization: a custom user field sent is stored on the new account.
   */
  public function testCustomFieldIsTakenFromPayload(): void {
    $this->createCustomField();
    $response = $this->register([self::CUSTOM_FIELD => 'sent']);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame('sent', $this->loadAccount()->get(self::CUSTOM_FIELD)->value);
  }

  /**
   * Name, mail and pass alone register the account.
   */
  public function testNominalRegistration(): void {
    $response = $this->register([]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $account = $this->loadAccount();
    $this->assertSame($this->name . '@example.com', $account->getEmail());
  }

  /**
   * Roles sent are ignored, the registration goes through.
   */
  public function testRolesAreIgnored(): void {
    $role = Role::create([
      'id' => strtolower($this->randomMachineName()),
      'label' => 'Registration fields test',
    ]);
    $role->save();
    $this->markEntityForCleanup($role);
    $response = $this->register([], [
      'roles' => [
        'data' => [
          ['type' => 'user_role--user_role', 'id' => $role->uuid()],
        ],
      ],
    ]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame([], $this->loadAccount()->getRoles(TRUE));
  }

  /**
   * Creates the custom text field on users.
   */
  protected function createCustomField(): void {
    FieldStorageConfig::create([
      'field_name' => self::CUSTOM_FIELD,
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => self::CUSTOM_FIELD,
      'entity_type' => 'user',
      'bundle' => 'user',
      'label' => 'Registration probe',
    ])->save();
  }

  /**
   * Attributes the site requires on every account (first name, last name...).
   *
   * @return array
   *   Values keyed by public field name.
   */
  protected function requiredSiteAttributes(): array {
    $attributes = [];
    $resource_type = \Drupal::service('jsonapi.resource_type.repository')->get('user', 'user');
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('user', 'user');
    foreach ($definitions as $field_name => $definition) {
      if ($definition->isRequired() && !$definition->getFieldStorageDefinition()->isBaseField()
        && in_array($definition->getType(), ['string', 'string_long'], TRUE)) {
        $attributes[$resource_type->getPublicName($field_name)] = 'Test';
      }
    }
    return $attributes;
  }

  /**
   * Registers an account over JSON:API as an anonymous visitor.
   *
   * @param array $attributes
   *   Attributes sent besides name, mail, pass and the required site fields.
   * @param array $relationships
   *   Relationships sent.
   *
   * @return \Psr\Http\Message\ResponseInterface
   *   The response.
   */
  protected function register(array $attributes, array $relationships = []): ResponseInterface {
    $attributes += [
      'name' => $this->name,
      'mail' => $this->name . '@example.com',
    ] + $this->requiredSiteAttributes();
    if (!\Drupal::config('user.settings')->get('verify_mail')) {
      $attributes['pass'] = ['value' => $this->randomString(16) . 'aA1!'];
    }
    $data = [
      'type' => 'user--user',
      'attributes' => $attributes,
    ];
    if ($relationships) {
      $data['relationships'] = $relationships;
    }
    $url = Url::fromRoute('jsonapi_user_resources.registration', [], ['absolute' => TRUE])->toString();
    return \Drupal::httpClient()->post($url, [
      'headers' => [
        'Accept' => 'application/vnd.api+json',
        'Content-Type' => 'application/vnd.api+json',
      ],
      'body' => json_encode(['data' => $data]),
      'http_errors' => FALSE,
    ]);
  }

  /**
   * Loads the account registered by the test.
   */
  protected function loadAccount(): User {
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache();
    $accounts = $storage->loadByProperties(['name' => $this->name]);
    $this->assertCount(1, $accounts);
    $account = reset($accounts);
    assert($account instanceof User);
    return $account;
  }

}
