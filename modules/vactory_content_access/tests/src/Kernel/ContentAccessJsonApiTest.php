<?php

namespace Drupal\Tests\vactory_content_access\Kernel;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\taxonomy\Entity\Term;
use Drupal\taxonomy\Entity\Vocabulary;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Restricted content through the real routes: JSON:API and the node page.
 *
 * A restricted node is denied to whoever may not read it on every route that
 * checks node access, the node page keeps its configured 404 or 403, the
 * access fields are only readable by content access administrators, and the
 * cached grants follow the user's groups (Redmine #71355).
 *
 * @group vactory_content_access
 */
#[RunTestsInSeparateProcesses]
class ContentAccessJsonApiTest extends KernelTestBase {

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
    'file',
    'serialization',
    'basic_auth',
    'jsonapi',
    'vactory_content_access',
  ];

  /**
   * The group term of the restricted node.
   */
  protected Term $group;

  /**
   * A user in the group of the restricted node.
   */
  protected UserInterface $member;

  /**
   * A user outside the group.
   */
  protected UserInterface $outsider;

  /**
   * The node restricted to the group.
   */
  protected NodeInterface $restricted;

  /**
   * A node of the same type with no restriction.
   */
  protected NodeInterface $public;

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
    $this->installConfig(['system', 'user', 'node', 'filter', 'jsonapi']);

    // Anonymous and the super user first, so test users are ordinary ones.
    User::create(['uid' => 0, 'name' => ''])->save();
    User::create(['uid' => 1, 'name' => 'admin', 'status' => 1])->save();

    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    Vocabulary::create(['vid' => 'users_groups', 'name' => 'Groups'])->save();
    // The user groups field, as vactory_espace_prive ships it.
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

    $this->grantPermissions(Role::load(RoleInterface::ANONYMOUS_ID), ['access content']);
    $this->group = Term::create(['vid' => 'users_groups', 'name' => 'Members']);
    $this->group->save();
    $this->member = $this->createUser(['access content']);
    $this->member->set('field_user_groups', [$this->group->id()])->save();
    $this->outsider = $this->createUser(['access content']);

    $this->restricted = Node::create([
      'type' => 'article',
      'title' => 'Restricted',
      'status' => 1,
      'field_content_access_groups' => [$this->group->id()],
    ]);
    $this->restricted->save();
    $this->public = Node::create([
      'type' => 'article',
      'title' => 'Public',
      'status' => 1,
    ]);
    $this->public->save();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Sets the access mode of the article type.
   */
  protected function setMode(bool $detail, bool $listing, ?int $redirect_to = NULL): void {
    $this->config('vactory_content_access.settings')
      ->set('article_content_type', (int) $detail)
      ->set('article_listing_access', (int) $listing)
      ->set('article_redirect_to', $redirect_to)
      ->save();
    node_access_rebuild();
  }

  /**
   * Sends a request through the HTTP kernel, as the given user or anonymous.
   */
  protected function request(string $path, ?UserInterface $user = NULL): Response {
    $server = [];
    if ($user) {
      $server['PHP_AUTH_USER'] = $user->getAccountName();
      $server['PHP_AUTH_PW'] = $user->passRaw;
    }
    $request = Request::create($path, 'GET', [], [], [], $server);
    $request->headers->set('Accept', 'application/vnd.api+json');
    $response = $this->container->get('http_kernel')->handle($request);
    // Each request starts with a fresh access cache.
    $this->container->get('entity_type.manager')->getAccessControlHandler('node')->resetCache();
    return $response;
  }

  /**
   * Decodes a JSON:API response.
   */
  protected function document(Response $response): array {
    return json_decode((string) $response->getContent(), TRUE) ?? [];
  }

  /**
   * Asserts a denied access: 403, or 401 when basic_auth asks to log in.
   */
  protected function assertDenied(Response $response, string $message): void {
    $this->assertContains($response->getStatusCode(), [401, 403], $message);
  }

  /**
   * The individual JSON:API URL of a node.
   */
  protected function individual(NodeInterface $node): string {
    return '/jsonapi/node/article/' . $node->uuid();
  }

  /**
   * Detail mode: a restricted node is denied to anonymous users via JSON:API.
   */
  public function testDetailModeJsonApiIndividual(): void {
    $this->setMode(TRUE, FALSE);

    $this->assertDenied($this->request($this->individual($this->restricted)), 'Anonymous: restricted node denied.');
    $this->assertSame(403, $this->request($this->individual($this->restricted), $this->outsider)->getStatusCode(), 'User outside the group: restricted node denied.');
    $this->assertSame(200, $this->request($this->individual($this->restricted), $this->member)->getStatusCode(), 'Group member: restricted node readable.');
    $this->assertSame(200, $this->request($this->individual($this->public))->getStatusCode(), 'Anonymous: unrestricted node readable.');
  }

  /**
   * Detail mode: a restricted node is absent from JSON:API collections.
   */
  public function testDetailModeJsonApiCollection(): void {
    $this->setMode(TRUE, FALSE);

    $titles = fn(Response $response) => array_map(fn($item) => $item['attributes']['title'], $this->document($response)['data'] ?? []);
    $this->assertSame(['Public'], $titles($this->request('/jsonapi/node/article')), 'Anonymous: only the unrestricted node.');
    $this->assertEqualsCanonicalizing(['Restricted', 'Public'], $titles($this->request('/jsonapi/node/article', $this->member)), 'Group member: both nodes.');
  }

  /**
   * The fields saying who may read a node are not in JSON:API responses.
   */
  public function testAccessFieldsNotExposed(): void {
    $this->setMode(TRUE, FALSE);

    $data = $this->document($this->request($this->individual($this->restricted), $this->member))['data'];
    $names = array_merge(array_keys($data['attributes']), array_keys($data['relationships']));
    $this->assertSame([], preg_grep('/^field_content_access_/', $names), 'No content access field for a reader.');

    $admin = $this->createUser(['access content', 'administer content access']);
    $admin->set('field_user_groups', [$this->group->id()])->save();
    $data = $this->document($this->request($this->individual($this->restricted), $admin))['data'];
    $this->assertArrayHasKey('field_content_access_groups', $data['relationships'], 'The content access administrator still reads them.');
  }

  /**
   * The access rules of the service: groups, extra users, roles, negation.
   */
  public function testAccessRules(): void {
    $editor = $this->createUser(['access content'], NULL, FALSE, ['roles' => []]);
    $editor_role = $editor->getRoles(TRUE)[0];
    // Saved and loaded again, as on a site (the negation is then "1").
    $node = function (array $values): NodeInterface {
      $node = Node::create($values + ['type' => 'article', 'title' => 'Rules', 'status' => 1]);
      $node->save();
      return Node::load($node->id());
    };
    $group = [$this->group->id()];
    $outsider = [$this->outsider->id()];
    // Node values, then the expected access of member, outsider and editor.
    $cases = [
      'no rule' => [[], [TRUE, TRUE, TRUE]],
      'group' => [['field_content_access_groups' => $group], [TRUE, FALSE, FALSE]],
      'extra user' => [['field_content_access_users' => $outsider], [FALSE, TRUE, FALSE]],
      'role' => [['field_content_access_roles' => [$editor_role]], [FALSE, FALSE, TRUE]],
      'negated role' => [
        [
          'field_content_access_roles' => [$editor_role],
          'field_content_access_negate_roles' => TRUE,
        ],
        [TRUE, TRUE, FALSE],
      ],
      'group or extra user' => [
        [
          'field_content_access_groups' => $group,
          'field_content_access_users' => $outsider,
        ],
        [TRUE, TRUE, FALSE],
      ],
    ];
    $users = ['member' => $this->member, 'outsider' => $this->outsider, 'editor' => $editor];
    $service = $this->container->get('vactory_content_access.access_manager');
    $fields = ['field_content_access_groups', 'field_content_access_users', 'field_content_access_roles'];
    foreach ($cases as $label => [$values, $expected]) {
      $subject = $node($values);
      foreach (array_combine(array_keys($users), $expected) as $name => $allowed) {
        $actual = $service->isAccessible($subject, ['article'], ...[...$fields, User::load($users[$name]->id())]);
        $this->assertSame($allowed, $actual, "$label: $name");
      }
    }
    $other_type = $node(['field_content_access_groups' => $group]);
    $this->assertNull($service->isAccessible($other_type, ['page'], ...[...$fields, $this->member]), 'Other type: NULL.');
  }

  /**
   * Detail mode, node page: the configured 404 or 403 is kept (unchanged).
   */
  public function testDetailModeNodePage(): void {
    $this->setMode(TRUE, FALSE);
    $this->assertSame(404, $this->request('/node/' . $this->restricted->id())->getStatusCode(), 'No redirect_to: 404.');

    $this->setMode(TRUE, FALSE, 403);
    $this->assertSame(403, $this->request('/node/' . $this->restricted->id())->getStatusCode(), 'redirect_to 403: 403.');
  }

  /**
   * Listing mode: leaving a group removes the access at once.
   */
  public function testListingModeGrantsFollowUserGroups(): void {
    $this->setMode(FALSE, TRUE);
    $this->assertDenied($this->request($this->individual($this->restricted)), 'Anonymous: restricted node denied.');
    $this->assertSame(200, $this->request($this->individual($this->restricted), $this->member)->getStatusCode(), 'Group member: restricted node readable.');

    $this->member->set('field_user_groups', [])->save();
    drupal_static_reset();
    $this->assertSame(403, $this->request($this->individual($this->restricted), $this->member)->getStatusCode(), 'Former member: restricted node denied without waiting for a cache.');
  }

}
