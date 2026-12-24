<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Serialization\Yaml;
use Drupal\Core\Database\Statement\FetchAs;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Internal account fields sent to the JSON:API registration resource.
 *
 * Goes through the HTTP kernel and the real route of jsonapi_user_resources
 * (POST /jsonapi/user/register), as an anonymous visitor, with registration
 * open to visitors. The vactory_decoupled module has too many dependencies to
 * be installed in a Kernel test: its registration subscribers are registered
 * from the module's own services.yml.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\UserRegistrationFieldsSubscriber
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class UserRegistrationInternalFieldsTest extends KernelTestBase {

  /**
   * Registration subscribers of vactory_decoupled.services.yml.
   */
  const SERVICES = [
    'vactory_decoupled.user_registration_fields_subscriber',
    'vactory_decoupled.user_registration_roles_subscriber',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'file',
    'serialization',
    'jsonapi',
    'jsonapi_resources',
    'jsonapi_user_resources',
  ];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $services = Yaml::decode(file_get_contents(dirname(__DIR__, 3) . '/vactory_decoupled.services.yml'));
    foreach (self::SERVICES as $id) {
      if (!isset($services['services'][$id])) {
        continue;
      }
      $definition = $services['services'][$id];
      $arguments = array_map(
        static fn(string $argument) => new Reference(ltrim($argument, '@')),
        $definition['arguments'] ?? []
      );
      $container->register($id, $definition['class'])
        ->setArguments($arguments)
        ->addTag('event_subscriber');
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'jsonapi']);
    $this->config('jsonapi.settings')->set('read_only', FALSE)->save();
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS)
      ->set('verify_mail', FALSE)
      ->save();
    // vactory_decoupled.settings is left absent: no profile field allowed and
    // no default role, as on a new site.
    // Anonymous (0) and the main administrator (1), as on a site.
    User::create(['uid' => 0, 'name' => '', 'status' => 0])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'mail' => 'admin@example.com', 'status' => 1])->save();
    Role::create(['id' => 'administrator', 'label' => 'Administrator', 'is_admin' => TRUE])->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Internal attributes of the account and a value sent for each.
   *
   * @return array
   *   Public attribute name and value.
   */
  public static function internalAttributes(): array {
    return [
      'uid 0' => ['drupal_internal__uid', 0],
      'uid 0 as string' => ['drupal_internal__uid', '0'],
      'other uid' => ['drupal_internal__uid', 5000],
      'uid 1' => ['drupal_internal__uid', 1],
      'uid' => ['uid', 5000],
      'created' => ['created', '2001-01-01T00:00:00+00:00'],
      'changed' => ['changed', '2001-01-01T00:00:00+00:00'],
      'access' => ['access', '2001-01-01T00:00:00+00:00'],
      'login' => ['login', '2001-01-01T00:00:00+00:00'],
      'init' => ['init', 'other@example.org'],
      'langcode' => ['langcode', 'ar'],
      'default_langcode' => ['default_langcode', FALSE],
    ];
  }

  /**
   * An internal attribute sent is refused, nothing is written.
   */
  #[DataProvider('internalAttributes')]
  public function testInternalAttributeIsRefused(string $attribute, $value): void {
    $before = $this->accountRows();
    $response = $this->postRegistration([$attribute => $value]);
    $this->assertRefused($response, $attribute, $before);
  }

  /**
   * The anonymous account number is refused in every registration mode.
   */
  public function testAnonymousNumberIsRefusedInEveryMode(): void {
    $modes = [
      [UserInterface::REGISTER_VISITORS, TRUE],
      [UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL, FALSE],
      [UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL, TRUE],
      [UserInterface::REGISTER_ADMINISTRATORS_ONLY, FALSE],
    ];
    foreach ($modes as [$register, $verify_mail]) {
      $this->config('user.settings')
        ->set('register', $register)
        ->set('verify_mail', $verify_mail)
        ->save();
      $before = $this->accountRows();
      $response = $this->postRegistration(['drupal_internal__uid' => 0], [], !$verify_mail);
      $this->assertRefused($response, 'drupal_internal__uid', $before);
    }
  }

  /**
   * A UUID sent by the client is refused: the site generates it.
   */
  public function testUuidIsRefused(): void {
    $before = $this->accountRows();
    $response = $this->postRegistration([], ['id' => $this->container->get('uuid')->generate()]);
    $this->assertRefused($response, 'id', $before);
  }

  /**
   * Status sent is decided by the site: approval required, account blocked.
   */
  public function testStatusIsDecidedBySite(): void {
    $this->config('user.settings')
      ->set('register', UserInterface::REGISTER_VISITORS_ADMINISTRATIVE_APPROVAL)
      ->save();
    $response = $this->postRegistration(['status' => TRUE]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertFalse($this->loadRegistered()->isActive());
  }

  /**
   * Roles sent are not granted, the registration goes through.
   */
  public function testRolesAreNotGranted(): void {
    $response = $this->postRegistration([], [
      'relationships' => [
        'roles' => [
          'data' => [
            [
              'type' => 'user_role--user_role',
              'id' => Role::load('administrator')->uuid(),
            ],
          ],
        ],
      ],
    ]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertSame([], $this->loadRegistered()->getRoles(TRUE));
  }

  /**
   * Name, mail and password register a normal, active account.
   */
  public function testLegitimateRegistration(): void {
    $response = $this->postRegistration([]);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $account = $this->loadRegistered();
    $this->assertSame('visitor@example.com', $account->getEmail());
    $this->assertTrue($account->isActive());
    $this->assertSame(2, (int) $account->id(), 'Next free account number.');
    $this->assertAnonymousIntact();
  }

  /**
   * With e-mail verification, name and mail register a blocked account.
   */
  public function testLegitimateRegistrationWithMailVerification(): void {
    $this->config('user.settings')->set('verify_mail', TRUE)->save();
    $response = $this->postRegistration([], [], FALSE);
    $this->assertSame(201, $response->getStatusCode(), (string) $response->getContent());
    $this->assertFalse($this->loadRegistered()->isActive());
  }

  /**
   * Posts a registration, as an anonymous visitor.
   *
   * @param array $attributes
   *   Attributes added to name, mail and password.
   * @param array $data
   *   Members added to the primary data (id, relationships).
   * @param bool $with_password
   *   Whether the password is sent.
   */
  protected function postRegistration(array $attributes, array $data = [], bool $with_password = TRUE): Response {
    $attributes += [
      'name' => 'visitor',
      'mail' => 'visitor@example.com',
    ];
    if ($with_password) {
      $attributes['pass'] = 'Visitor-secret-1';
    }
    $document = [
      'data' => [
        'type' => 'user--user',
        'attributes' => $attributes,
      ] + $data,
    ];
    $request = Request::create('/jsonapi/user/register', 'POST', [], [], [], [
      'CONTENT_TYPE' => 'application/vnd.api+json',
      'HTTP_ACCEPT' => 'application/vnd.api+json',
    ], Json::encode($document));
    return $this->container->get('http_kernel')->handle($request);
  }

  /**
   * Asserts a registration was refused, naming the field, with no write.
   */
  protected function assertRefused(Response $response, string $field, array $before): void {
    $body = (string) $response->getContent();
    $this->assertSame(403, $response->getStatusCode(), $body);
    $this->assertStringContainsString('The following fields cannot be set on registration: ' . $field . '.', $body);
    $this->assertSame($before, $this->accountRows(), 'No account is written or changed.');
    $this->assertAnonymousIntact();
  }

  /**
   * Asserts the anonymous account row is unchanged.
   */
  protected function assertAnonymousIntact(): void {
    $row = $this->container->get('database')
      ->query('SELECT uid, name, mail, status FROM {users_field_data} WHERE uid = 0')
      ->fetchAll(FetchAs::Associative);
    $this->assertSame([['uid' => '0', 'name' => '', 'mail' => NULL, 'status' => '0']], array_map(
      static fn(array $r) => array_map(static fn($v) => $v === NULL ? NULL : (string) $v, $r),
      $row
    ));
  }

  /**
   * All account rows, base and data tables.
   */
  protected function accountRows(): array {
    $database = $this->container->get('database');
    return [
      $database->query('SELECT uid, uuid FROM {users} ORDER BY uid')->fetchAll(FetchAs::Associative),
      $database->query('SELECT uid, name, mail, status, created FROM {users_field_data} ORDER BY uid')->fetchAll(FetchAs::Associative),
    ];
  }

  /**
   * Loads the account registered by the test.
   */
  protected function loadRegistered(): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache();
    $accounts = $storage->loadByProperties(['name' => 'visitor']);
    $this->assertCount(1, $accounts);
    return reset($accounts);
  }

}
