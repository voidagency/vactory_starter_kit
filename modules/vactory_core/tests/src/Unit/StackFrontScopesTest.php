<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\consumers\Entity\Consumer;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\EntityTypeRepositoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;
use Drupal\user\Entity\Role;
use Drupal\user\RoleInterface;

/**
 * OAuth clients of a scripts/stack instance (Redmine #73152).
 *
 * With simple_oauth 6, a token gets the default scopes of its client, limited
 * to the roles of its user. A site migrated from simple_oauth 5 has one scope
 * per role (simple_oauth_update_8604) opened to the user grants
 * (vactory_decoupled); a new install has only "authenticated". The stack
 * creates the role scopes and gives the front client the "administrator"
 * scope: an editor previews drafts through the front, a plain user keeps their
 * own permissions. Runs the functions of setup.php on in-memory entities.
 *
 * @group vactory_core
 */
class StackFrontScopesTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Install file of vactory_decoupled (user grants opened on role scopes).
   */
  private const DECOUPLED_INSTALL = __DIR__ . '/../../../../vactory_decoupled/vactory_decoupled.install';

  /**
   * Scopes of the site, by id.
   *
   * @var object[]
   */
  private array $scopes = [];

  /**
   * Number of scope saves.
   */
  private int $saves = 0;

  /**
   * Roles of the site.
   *
   * @var \Drupal\user\RoleInterface[]
   */
  private array $roles = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!function_exists('stack_client_privileges')) {
      // Setup script of the stack, absent from the Composer package.
      $setup = $this->requireRepositoryPath('scripts/stack/lib/setup.php');
      // Read by setup.php: an unknown step, so that no step runs.
      // phpcs:ignore DrupalPractice.CodeAnalysis.VariableAnalysis.UnusedVariable
      $extra = ['--load-only'];
      try {
        include $setup;
      }
      catch (\InvalidArgumentException) {
        // Unknown step: the functions are declared, no step has run.
      }
    }
    foreach (['anonymous', 'authenticated', 'administrator', 'webmaster'] as $id) {
      $role = $this->createMock(RoleInterface::class);
      $role->method('id')->willReturn($id);
      $role->method('label')->willReturn(ucfirst($id));
      $this->roles[$id] = $role;
    }

    $container = new ContainerBuilder();
    $repository = $this->createMock(EntityTypeRepositoryInterface::class);
    $repository->method('getEntityTypeFromClass')->willReturnMap([
      [Role::class, 'user_role'],
      [Oauth2Scope::class, 'oauth2_scope'],
    ]);
    $container->set('entity_type.repository', $repository);

    $role_storage = $this->createMock(EntityStorageInterface::class);
    $role_storage->method('loadMultiple')->willReturnCallback(fn() => $this->roles);
    $scope_storage = $this->createMock(EntityStorageInterface::class);
    $scope_storage->method('load')->willReturnCallback(fn($id) => $this->scopes[$id] ?? NULL);
    $scope_storage->method('loadMultiple')->willReturnCallback(fn() => $this->scopes);
    $scope_storage->method('loadByProperties')->willReturnCallback(
      fn(array $values) => array_filter($this->scopes, fn($scope) => $scope->getName() === $values['name']),
    );
    $scope_storage->method('create')->willReturnCallback(fn(array $values) => $this->scope($values));
    $manager = $this->createMock(EntityTypeManagerInterface::class);
    $manager->method('getStorage')->willReturnMap([
      ['user_role', $role_storage],
      ['oauth2_scope', $scope_storage],
    ]);
    $container->set('entity_type.manager', $manager);

    $grants = new class() {

      /**
       * Grants of a site with simple_oauth 6 and its password grant.
       */
      public function getDefinitions(): array {
        $grants = ['authorization_code', 'client_credentials', 'refresh_token', 'password'];
        return array_fill_keys($grants, ['label' => 'grant']);
      }

    };
    $container->set('plugin.manager.oauth2_grant.processor', $grants);

    $module_handler = $this->createMock(ModuleHandlerInterface::class);
    $module_handler->method('loadInclude')->willReturnCallback(function (string $module, string $type) {
      $this->assertSame(['vactory_decoupled', 'install'], [$module, $type]);
      require_once self::DECOUPLED_INSTALL;
      return self::DECOUPLED_INSTALL;
    });
    $container->set('module_handler', $module_handler);
    \Drupal::setContainer($container);
  }

  /**
   * In-memory scope: the methods that setup.php and vactory_decoupled call.
   */
  private function scope(array $values): object {
    $test = $this;
    return new class($values, $test) {

      public function __construct(
        public array $values,
        private readonly StackFrontScopesTest $test,
      ) {}

      /**
       * Scope id.
       */
      public function id(): string {
        return $this->values['id'] ?? $this->values['name'];
      }

      /**
       * Scope name.
       */
      public function getName(): string {
        return $this->values['name'];
      }

      /**
       * Grants of the scope.
       */
      public function getGrantTypes(): array {
        return $this->values['grant_types'] ?? [];
      }

      /**
       * Property of the scope.
       */
      public function get(string $key): mixed {
        return $this->values[$key] ?? NULL;
      }

      /**
       * Sets a property of the scope.
       */
      public function set(string $key, mixed $value): static {
        $this->values[$key] = $value;
        return $this;
      }

      /**
       * Saves the scope in the site.
       */
      public function save(): int {
        $this->test->saveScope($this);
        return 1;
      }

    };
  }

  /**
   * Stores a scope (called by the in-memory scopes).
   */
  public function saveScope(object $scope): void {
    $this->scopes[$scope->id()] = $scope;
    $this->saves++;
  }

  /**
   * Front client, with or without the roles field of simple_oauth 5.
   *
   * @return array
   *   [$consumer, $values]: $values holds what setup.php sets on the client.
   */
  private function consumer(bool $roles_field): array {
    $values = new \ArrayObject();
    $consumer = $this->createMock(Consumer::class);
    $consumer->method('hasField')->willReturnCallback(fn($name) => $name === 'roles' && $roles_field);
    $consumer->method('set')->willReturnCallback(function ($name, $value) use ($values, $consumer) {
      $values[$name] = $value;
      return $consumer;
    });
    return [$consumer, $values];
  }

  /**
   * Simple_oauth 6: one scope per role, the front gets "administrator".
   */
  public function testFrontClientGetsAdministratorScope(): void {
    [$consumer, $values] = $this->consumer(FALSE);
    stack_client_privileges($consumer, FALSE);

    $this->assertSame([['scope_id' => 'administrator']], $values['scopes']);
    $this->assertSame(['administrator', 'authenticated', 'webmaster'], $this->sortedIds());
    foreach ($this->scopes as $id => $scope) {
      $this->assertSame($id, $scope->getName());
      $this->assertSame(Oauth2ScopeInterface::GRANULARITY_ROLE, $scope->get('granularity_id'));
      $this->assertSame([Oauth2ScopeInterface::GRANULARITY_ROLE => $id], $scope->get('granularity_configuration'));
      // Opened to the user grants by vactory_decoupled, not to
      // client_credentials: the front has no user of its own.
      $grants = array_keys(array_filter($scope->getGrantTypes(), fn($grant) => !empty($grant['status'])));
      sort($grants);
      $this->assertSame(['authorization_code', 'password', 'refresh_token'], $grants, $id);
    }
  }

  /**
   * A second "stack up" changes nothing: no new scope, no save.
   */
  public function testRoleScopesIdempotent(): void {
    [$consumer, $values] = $this->consumer(FALSE);
    stack_client_privileges($consumer, FALSE);
    $saves = $this->saves;
    $before = array_map(fn($scope) => $scope->values, $this->scopes);

    stack_client_privileges($consumer, FALSE);
    $this->assertSame($saves, $this->saves);
    $this->assertSame($before, array_map(fn($scope) => $scope->values, $this->scopes));
    $this->assertSame([['scope_id' => 'administrator']], $values['scopes']);
  }

  /**
   * An existing role scope (migrated site) is kept, only opened to grants.
   */
  public function testExistingRoleScopeKept(): void {
    $this->saveScope($this->scope([
      'id' => 'administrator',
      'name' => 'administrator',
      'description' => 'Site description',
      'grant_types' => ['client_credentials' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => 'administrator'],
    ]));
    [$consumer, $values] = $this->consumer(FALSE);
    stack_client_privileges($consumer, FALSE);

    $scope = $this->scopes['administrator'];
    $this->assertSame('Site description', $scope->get('description'));
    $this->assertNotEmpty($scope->getGrantTypes()['client_credentials']['status']);
    $this->assertNotEmpty($scope->getGrantTypes()['password']['status']);
    $this->assertSame([['scope_id' => 'administrator']], $values['scopes']);
  }

  /**
   * A scope "administrator" that is not the role scope is not given.
   */
  public function testForeignAdministratorScopeNotGiven(): void {
    $this->saveScope($this->scope([
      'id' => 'administrator',
      'name' => 'administrator',
      'grant_types' => ['authorization_code' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_PERMISSION,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_PERMISSION => 'administer site configuration'],
    ]));
    [$consumer, $values] = $this->consumer(FALSE);
    $this->expectOutputRegex('/administrator/');
    stack_client_privileges($consumer, FALSE);
    $this->assertSame([], $values['scopes']);
  }

  /**
   * Simple_oauth 5: no role on the front, no scope created.
   */
  public function testSimpleOauth5FrontWithoutRole(): void {
    [$consumer, $values] = $this->consumer(TRUE);
    stack_client_privileges($consumer, FALSE);
    $this->assertSame([], $values['roles']);
    $this->assertArrayNotHasKey('scopes', $values->getArrayCopy());
    $this->assertSame([], $this->scopes);
  }

  /**
   * Sorted ids of the scopes of the site.
   */
  private function sortedIds(): array {
    $ids = array_keys($this->scopes);
    sort($ids);
    return $ids;
  }

}
