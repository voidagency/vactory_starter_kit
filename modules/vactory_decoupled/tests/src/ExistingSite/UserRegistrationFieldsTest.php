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
 * Only name, mail and pass are accepted, plus the profile fields allowed in
 * the back office (vactory_decoupled.settings:registration_allowed_fields).
 * Roles and status are decided by the site. Any other field is refused (403)
 * and no account is created. Goes through the real route
 * (POST /api/user/register), as an anonymous visitor.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\UserRegistrationFieldsSubscriber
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
    // The site's own required fields (first name, last name...) must be
    // allowed for any registration to go through.
    $this->setAllowedFields(array_keys($this->requiredSiteFields()));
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
   *   Public field name and value sent (NULL: a new UUID).
   */
  public static function sensitiveFields(): array {
    return [
      'init' => ['init', 'other@example.org'],
      'uuid' => ['uuid', NULL],
      'langcode' => ['langcode', 'ar'],
      'preferred_langcode' => ['preferred_langcode', 'ar'],
      'preferred_admin_langcode' => ['preferred_admin_langcode', 'ar'],
      'access' => ['access', 1234567],
      'login' => ['login', 1234567],
      'timezone' => ['timezone', 'Asia/Tokyo'],
    ];
  }

  /**
   * Each field sent, not allowed in the back office, is refused.
   *
   * @dataProvider sensitiveFields
   */
  public function testSensitiveFieldIsRefused(string $field, $value): void {
    $value ??= \Drupal::service('uuid')->generate();
    $this->assertRefused($this->register([$field => $value]), $field);
  }

  /**
   * A custom user field sent, not allowed in the back office, is refused.
   */
  public function testCustomFieldIsRefused(): void {
    $this->createCustomField();
    $this->assertRefused($this->register([self::CUSTOM_FIELD => 'sent']), self::CUSTOM_FIELD);
  }

  /**
   * A custom user field allowed in the back office is stored.
   */
  public function testAllowedCustomFieldIsStored(): void {
    $this->createCustomField();
    $allowed = \Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields');
    $this->setAllowedFields(array_merge($allowed, [self::CUSTOM_FIELD]));
    $response = $this->register([self::CUSTOM_FIELD => 'sent']);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame('sent', $this->loadAccount()->get(self::CUSTOM_FIELD)->value);
  }

  /**
   * An allowed base field (timezone) is stored, the others stay refused.
   */
  public function testAllowedBaseFieldIsStored(): void {
    $allowed = \Drupal::config('vactory_decoupled.settings')->get('registration_allowed_fields');
    $this->setAllowedFields(array_merge($allowed, ['timezone', 'init']));
    $this->assertRefused($this->register(['timezone' => 'Asia/Tokyo', 'init' => 'other@example.org']), 'init');
    $response = $this->register(['timezone' => 'Asia/Tokyo']);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $this->assertSame('Asia/Tokyo', $this->loadAccount()->getTimeZone());
  }

  /**
   * Status sent is accepted and decided by the site.
   */
  public function testStatusIsDecidedBySite(): void {
    $response = $this->register(['status' => TRUE]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getBody());
    $settings = \Drupal::config('user.settings');
    $expected = $settings->get('register') === UserInterface::REGISTER_VISITORS && !$settings->get('verify_mail');
    $this->assertSame($expected, $this->loadAccount()->isActive());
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
   * Sets the profile fields accepted on registration.
   */
  protected function setAllowedFields(array $fields): void {
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->set('registration_allowed_fields', $fields)
      ->save();
  }

  /**
   * Asserts a registration was refused, naming the field, with no account.
   */
  protected function assertRefused(ResponseInterface $response, string $field): void {
    $body = (string) $response->getBody();
    $this->assertSame(403, $response->getStatusCode(), $body);
    $this->assertStringContainsString('cannot be set on registration', $body);
    $this->assertMatchesRegularExpression('/[:,] ' . preg_quote($field, '/') . '[,.]/', $body);
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache();
    $this->assertSame([], $storage->loadByProperties(['name' => $this->name]), 'No account is created.');
  }

  /**
   * Text fields the site requires on every account (first name, last name...).
   *
   * @return array
   *   Public field names, keyed by internal field name.
   */
  protected function requiredSiteFields(): array {
    $fields = [];
    $resource_type = \Drupal::service('jsonapi.resource_type.repository')->get('user', 'user');
    $definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('user', 'user');
    foreach ($definitions as $field_name => $definition) {
      if ($definition->isRequired() && !$definition->getFieldStorageDefinition()->isBaseField()
        && in_array($definition->getType(), ['string', 'string_long'], TRUE)) {
        $fields[$field_name] = $resource_type->getPublicName($field_name);
      }
    }
    return $fields;
  }

  /**
   * Attributes the site requires on every account.
   *
   * @return array
   *   Values keyed by public field name.
   */
  protected function requiredSiteAttributes(): array {
    return array_fill_keys($this->requiredSiteFields(), 'Test');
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
