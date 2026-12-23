<?php

namespace Drupal\Tests\vactory_content_access\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\vactory_content_access\Form\ContentAccessSettings;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The access check of a node and the settings form (Redmine #73033).
 *
 * The negation of the roles and the uid 1 were compared with strings: a node
 * not reloaded from the database (TRUE, not "1") ignored the negation, and a
 * user created in the request (uid 1 as an integer) lost its bypass.
 *
 * @group vactory_content_access
 */
#[RunTestsInSeparateProcesses]
class ContentAccessCheckTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * The module settings have no schema (keys named after each node type).
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'filter',
    'text',
    'node',
    'taxonomy',
    'vactory_content_access',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('taxonomy_term');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'node', 'filter']);
    User::create(['uid' => 0, 'name' => ''])->save();
    // Test users are ordinary ones.
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'users_groups', 'name' => 'Groups'])->save();
    FieldStorageConfig::create([
      'field_name' => 'field_user_groups',
      'entity_type' => 'user',
      'type' => 'entity_reference',
      'cardinality' => -1,
      'settings' => ['target_type' => 'taxonomy_term'],
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_user_groups',
      'entity_type' => 'user',
      'bundle' => 'user',
    ])->save();
  }

  /**
   * Checks the node for the user, as the node access hooks do.
   */
  protected function isAccessible(Node $node, User $user): ?bool {
    return $this->container->get('vactory_content_access.access_manager')
      ->isAccessible($node, ['article'], 'field_content_access_groups', 'field_content_access_users', 'field_content_access_roles', $user);
  }

  /**
   * Negated roles deny their members, node reloaded or not.
   */
  public function testNegatedRolesOnNodeNotReloaded(): void {
    Role::create(['id' => 'editor', 'label' => 'Editor'])->save();
    $editor = $this->createUser([], NULL, FALSE, ['roles' => ['editor']]);
    $node = Node::create([
      'type' => 'article',
      'title' => 'Not for editors',
      'field_content_access_roles' => ['editor'],
      'field_content_access_negate_roles' => TRUE,
    ]);
    $node->save();

    $this->assertFalse($this->isAccessible($node, $editor), 'Node in memory: the negation applies.');
    $this->assertFalse($this->isAccessible(Node::load($node->id()), $editor), 'Node reloaded: the negation applies.');
  }

  /**
   * The user 1 reads every node, its ID an integer or a string.
   */
  public function testUserOneBypass(): void {
    $group = Term::create(['vid' => 'users_groups', 'name' => 'Members']);
    $group->save();
    // The ID of an entity created in the request is an integer.
    $admin = User::create(['uid' => 1, 'name' => 'admin', 'status' => 1]);
    $node = Node::create([
      'type' => 'article',
      'title' => 'Members only',
      'field_content_access_groups' => [$group->id()],
    ]);
    $node->save();

    $this->assertTrue($this->isAccessible($node, $admin), 'User 1 created in the request (integer ID).');
    $this->assertTrue($this->isAccessible($node, User::load(1)), 'User 1 loaded (string ID).');
  }

  /**
   * The settings form selects the 404 option by default, by its key.
   */
  public function testRedirectDefaultIsTheOptionKey(): void {
    $form = $this->container->get('form_builder')->buildForm(ContentAccessSettings::class, new FormState());
    $element = $form['content_type_detail']['article']['article_redirect_to'];
    $this->assertSame(404, $element['#default_value']);
    $this->assertArrayHasKey($element['#default_value'], $element['#options']);
  }

  /**
   * The old function names still work, and are deprecated.
   */
  public function testOldFunctionNamesDeprecated(): void {
    $node = Node::create(['type' => 'article', 'title' => 'Public']);
    $deprecations = [];
    set_error_handler(function (int $errno, string $message) use (&$deprecations) {
      $deprecations[] = $message;
      return TRUE;
    }, E_USER_DEPRECATED);
    try {
      $result = is_private_node($node);
      flush_user_access_cache();
    }
    finally {
      restore_error_handler();
    }
    $this->assertFalse($result);
    $this->assertSame($result, vactory_content_access_is_private_node($node));
    $this->assertCount(2, $deprecations);
    $this->assertStringContainsString('is_private_node() is deprecated', $deprecations[0]);
    $this->assertStringContainsString('flush_user_access_cache() is deprecated', $deprecations[1]);
  }

}
