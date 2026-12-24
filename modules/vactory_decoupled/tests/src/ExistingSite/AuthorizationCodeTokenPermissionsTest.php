<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\Component\Utility\Crypt;
use Drupal\consumers\Entity\Consumer;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\pathauto\PathautoState;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Permissions of an authorization code token, over HTTP, as the front gets it.
 *
 * The "drupal" provider of the front (NextAuth, preview from the back office
 * through /account/sessionless) logs in with the authorization code grant
 * and asks for the "openid" scope only. With simple_oauth 6, such a token had
 * no permission at all: 403 on the content, even for an editor who previews
 * a draft (Redmine #72974). The token now gets the scopes configured on
 * its client, never scopes derived from the roles of its user.
 *
 * The test logs in with a Drupal session, goes through /oauth/authorize,
 * exchanges the code on /oauth/token, then reads the content with the token.
 *
 * @group vactory_decoupled
 * @group vactory_auth_characterization
 */
class AuthorizationCodeTokenPermissionsTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'vactory_decoupled_router',
    'simple_oauth',
    'consumers',
    'jsonapi',
  ];

  /**
   * Password of the test accounts.
   */
  private const PASSWORD = 'Test-Pass-72974!';

  /**
   * Redirect URI of the test client (never called: the code is read from it).
   */
  private const REDIRECT_URI = 'https://front.example.com/api/auth/callback/drupal';

  /**
   * Role allowed to see and edit the drafts, with its role scope.
   */
  private string $editorRole = '';

  /**
   * An account with the editor role.
   */
  private UserInterface $editor;

  /**
   * An account without the editor role.
   */
  private UserInterface $member;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->modifyConfigValue('vactory_decoupled.settings', 'routes', '');
    // An editor of the site: with content moderation, editing a draft also
    // takes a transition of its workflow.
    $permissions = array_intersect([
      'access content',
      'view any unpublished content',
      'edit any vactory_page content',
      'use editorial transition create_new_draft',
    ], array_keys(\Drupal::service('user.permissions')->getPermissions()));
    $this->editorRole = $this->createRole(array_values($permissions));
    $this->createRoleScope($this->editorRole, ['authorization_code', 'refresh_token']);
    $this->editor = $this->createUser([], NULL, FALSE, [
      'pass' => self::PASSWORD,
      'roles' => [$this->editorRole],
    ]);
    $this->member = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD]);
    // The client of the front, configured with the scope of the editor role.
    $this->setUpAuthorizationCodeClient([$this->editorRole]);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * Token asked with "openid" only: it reads the published content.
   */
  public function testOpenidToken(): void {
    $node = $this->createPage(TRUE);
    $this->assertContentStatus(200, $node, NULL, 'anonymous');

    $token = $this->authorizationCodeToken($this->member, 'openid');
    $this->assertContains('authenticated', $this->tokenScopes($token['access_token']));
    $this->assertContentStatus(200, $node, $token['access_token'], 'member, openid');
    $menu = $this->bearerGet('/_menus?menu_name=footer', $token['access_token']);
    $this->assertSame(200, $menu['status'], 'Menus, member, openid: ' . substr($menu['raw'], 0, 300));
  }

  /**
   * An editor previews a draft through the client with the role scope.
   */
  public function testEditorDraft(): void {
    $draft = $this->createPage(FALSE);
    $published = $this->createPage(TRUE);
    $this->assertContentStatus(403, $draft, NULL, 'anonymous');

    $token = $this->authorizationCodeToken($this->editor, 'openid');
    $this->assertEqualsCanonicalizing(['authenticated', $this->editorRole], $this->tokenScopes($token['access_token']));
    $this->assertContentStatus(200, $published, $token['access_token'], 'editor, openid, published');
    $this->assertContentStatus(200, $draft, $token['access_token'], 'editor, openid');

    $refreshed = $this->frontRefresh($token['refresh_token']);
    $this->assertSame(200, $refreshed['status'], $refreshed['raw']);
    $this->assertContentStatus(200, $draft, $refreshed['body']['access_token'], 'editor, refreshed');
  }

  /**
   * An account without the role does not read the draft, same client.
   *
   * The token carries the scope of the client; simple_oauth limits it to the
   * roles of its user.
   */
  public function testMemberDraft(): void {
    $draft = $this->createPage(FALSE);
    $this->assertContentStatus(403, $draft, NULL, 'anonymous');

    $token = $this->authorizationCodeToken($this->member, 'openid');
    $this->assertContentStatus(403, $draft, $token['access_token'], 'member, openid');
  }

  /**
   * A client without scopes gives "authenticated" only, even to an editor.
   */
  public function testClientWithoutScopes(): void {
    $draft = $this->createPage(FALSE);
    $published = $this->createPage(TRUE);
    $this->setUpAuthorizationCodeClient();

    $token = $this->authorizationCodeToken($this->editor, 'openid');
    $this->assertSame(['authenticated'], $this->tokenScopes($token['access_token']));
    $this->assertContentStatus(200, $published, $token['access_token'], 'editor, client without scopes');
    $this->assertContentStatus(403, $draft, $token['access_token'], 'editor, client without scopes');
  }

  /**
   * An administrator through a client without scopes: no admin right.
   *
   * The role has its scope, enabled for authorization_code (as
   * simple_oauth_update_8604() creates it): it is not given to the token.
   */
  public function testAdministratorClientWithoutScopes(): void {
    $rid = 'test_admin_' . strtolower($this->randomMachineName(8));
    $role = Role::create(['id' => $rid, 'label' => $rid, 'is_admin' => TRUE]);
    $role->save();
    $this->markEntityForCleanup($role);
    $this->createRoleScope($rid, ['authorization_code', 'refresh_token']);
    $admin = $this->createUser([], NULL, FALSE, ['pass' => self::PASSWORD, 'roles' => [$rid]]);
    $other = $this->createUser();
    $this->setUpAuthorizationCodeClient();

    $token = $this->authorizationCodeToken($admin, 'openid');
    $this->assertSame(['authenticated'], $this->tokenScopes($token['access_token']));
    $url = Url::fromRoute('jsonapi.user--user.individual', ['entity' => $other->uuid()])->toString();
    $response = $this->bearerGet($url, $token['access_token'], ['Accept' => 'application/vnd.api+json']);
    $this->assertSame(200, $response['status'], $response['raw']);
    $this->assertArrayNotHasKey('mail', $response['body']['data']['attributes'], 'No "administer users" through the token.');
    $users = $this->bearerGet('/admin/people', $token['access_token'], ['Accept' => 'text/html']);
    $this->assertSame(403, $users['status'], 'Admin page refused to the token.');
  }

  /**
   * A scope that carries permissions is kept as asked: nothing is added.
   */
  public function testRequestedScopeKept(): void {
    $draft = $this->createPage(FALSE);
    $published = $this->createPage(TRUE);

    $token = $this->authorizationCodeToken($this->editor, 'openid authenticated');
    $this->assertSame(['authenticated'], $this->tokenScopes($token['access_token']));
    $this->assertContentStatus(200, $published, $token['access_token'], 'editor, openid authenticated');
    $this->assertContentStatus(403, $draft, $token['access_token'], 'editor, openid authenticated');
  }

  /**
   * The authorization code scopes of the client replace its other scopes.
   *
   * A scope of the client that is not enabled for authorization_code is
   * never added.
   */
  public function testClientScopesRespected(): void {
    $draft = $this->createPage(FALSE);
    $published = $this->createPage(TRUE);
    $password_only = $this->createRole(['access content', 'view any unpublished content']);
    $this->createRoleScope($password_only, ['password']);
    $this->editor->addRole($password_only);
    $this->editor->save();

    $this->setUpAuthorizationCodeClient([$this->editorRole, $password_only]);
    $token = $this->authorizationCodeToken($this->editor, 'openid');
    $this->assertEqualsCanonicalizing(['authenticated', $this->editorRole], $this->tokenScopes($token['access_token']), 'Scope not enabled for authorization_code left out.');

    $this->setUpAuthorizationCodeClient([$this->editorRole], ['authenticated']);
    $token = $this->authorizationCodeToken($this->editor, 'openid');
    $this->assertSame(['authenticated'], $this->tokenScopes($token['access_token']));
    $this->assertContentStatus(200, $published, $token['access_token'], 'editor, client limited to authenticated');
    $this->assertContentStatus(403, $draft, $token['access_token'], 'editor, client limited to authenticated');
  }

  /**
   * Creates an authorization code client, as the front's.
   *
   * @param string[] $scopes
   *   Scopes of the client (field "scopes").
   * @param string[] $authorization_code_scopes
   *   Authorization code scopes of the client.
   */
  private function setUpAuthorizationCodeClient(array $scopes = [], array $authorization_code_scopes = []): void {
    $this->setUpOauth(['authorization_code', 'refresh_token'], [], $scopes);
    $consumers = \Drupal::entityTypeManager()->getStorage('consumer')->loadByProperties(['client_id' => $this->clientId]);
    $consumer = reset($consumers);
    $this->assertInstanceOf(Consumer::class, $consumer);
    $consumer->set('redirect', self::REDIRECT_URI);
    $consumer->set('automatic_authorization', TRUE);
    $consumer->set('authorization_code_scopes', array_map(fn($scope) => ['scope_id' => $scope], $authorization_code_scopes));
    $consumer->save();
  }

  /**
   * Logs in, authorizes the client and exchanges the code for a token.
   *
   * @return array
   *   The token response: access_token, refresh_token...
   */
  private function authorizationCodeToken(UserInterface $account, string $scope): array {
    // One-time login link: the JSON login route of core is closed by
    // vactory_admin_hardening (Redmine #73383). A fresh browser session: a
    // second call in the same test must not reuse the first account.
    $this->getSession()->reset();
    // The link signs the last login time: a previous login in the same test
    // makes the hash of the in-memory account stale (core reloads it too, in
    // UiHelperTrait::drupalLogin()).
    $account = \Drupal::entityTypeManager()->getStorage('user')->loadUnchanged($account->id());
    $this->drupalGet(user_pass_reset_url($account) . '/login', [
      'query' => ['destination' => 'session/token'],
    ]);
    $cookie = \Drupal::service('session_configuration')->getOptions(\Drupal::request())['name'];
    $session_id = (string) $this->getSession()->getCookie($cookie);
    $this->assertNotSame('', $session_id, 'A session is open');
    $uid = \Drupal::database()->select('sessions', 's')
      ->fields('s', ['uid'])
      ->condition('sid', Crypt::hashBase64($session_id))
      ->execute()
      ->fetchField();
    $this->assertSame((int) $account->id(), (int) $uid, 'The session belongs to ' . $account->getAccountName());
    $jar = CookieJar::fromArray([$cookie => $session_id], (string) parse_url($this->baseUrl, PHP_URL_HOST));

    $location = Url::fromRoute('oauth2_token.authorize', [], [
      'query' => [
        'response_type' => 'code',
        'client_id' => $this->clientId,
        'redirect_uri' => self::REDIRECT_URI,
        'scope' => $scope,
        'state' => $this->randomMachineName(16),
      ],
    ])->toString();
    $chain = [];
    for ($i = 0; $i < 5 && !str_starts_with($location, self::REDIRECT_URI); $i++) {
      $url = str_starts_with($location, 'http') ? $location : $this->baseUrl . $location;
      $response = \Drupal::httpClient()->request('GET', $url, [
        'cookies' => $jar,
        'allow_redirects' => FALSE,
        'http_errors' => FALSE,
      ]);
      $chain[] = $response->getStatusCode() . ' ' . $url;
      $location = $response->getHeaderLine('Location');
    }
    $this->assertStringStartsWith(self::REDIRECT_URI, $location, "Authorize redirects to the client:\n" . implode("\n", $chain));
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
    $this->assertNotEmpty($query['code'], $location);

    $token = $this->post('/oauth/token', [
      'grant_type' => 'authorization_code',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'redirect_uri' => self::REDIRECT_URI,
      'code' => $query['code'],
    ]);
    $this->assertSame(200, $token['status'], $token['raw']);
    return $token['body'];
  }

  /**
   * Returns the "scope" claim of an access token, without the OpenID ones.
   */
  private function tokenScopes(string $access_token): array {
    $payload = explode('.', $access_token)[1] ?? '';
    $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), TRUE);
    return array_values(array_diff($claims['scope'] ?? [], ['openid']));
  }

  /**
   * Creates the scope of a role, as simple_oauth_update_8604() does.
   *
   * @param string $rid
   *   The role.
   * @param string[] $grants
   *   Grants enabled on the scope.
   */
  private function createRoleScope(string $rid, array $grants): void {
    $scope = Oauth2Scope::create([
      'id' => $rid,
      'name' => $rid,
      'description' => $rid,
      'grant_types' => array_fill_keys($grants, ['status' => TRUE]),
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => $rid],
    ]);
    $scope->save();
    $this->markEntityForCleanup($scope);
  }

  /**
   * Creates a page with an alias.
   */
  private function createPage(bool $published): NodeInterface {
    $values = [
      'type' => 'vactory_page',
      'title' => 'Test 72974 ' . $this->randomMachineName(),
      'status' => (int) $published,
      'langcode' => 'en',
      'path' => [
        'alias' => '/test-72974-' . strtolower($this->randomMachineName(10)),
        'pathauto' => PathautoState::SKIP,
      ],
    ];
    $fields = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', 'vactory_page');
    if (isset($fields['moderation_state'])) {
      $values['moderation_state'] = $published ? 'published' : 'draft';
    }
    return $this->createNode($values);
  }

  /**
   * Asserts the access to the node on JSON:API and the router.
   *
   * The router is called as the front previews a page ("preview=true": a
   * draft is resolved for a user who can edit it). It resolves a node out of
   * reach to the error page (200, with "routerStatus=404" in its JSON:API
   * link), or answers 403 without the "access content" permission.
   */
  private function assertContentStatus(int $expected, NodeInterface $node, ?string $token, string $case): void {
    $jsonapi = Url::fromRoute('jsonapi.node--vactory_page.individual', ['entity' => $node->uuid()])->toString();
    $response = $this->bearerGet($jsonapi, $token, ['Accept' => 'application/vnd.api+json']);
    $this->assertSame($expected, $response['status'], "JSON:API, $case: " . substr($response['raw'], 0, 300));
    $alias = $node->get('path')->alias;
    $response = $this->bearerGet('/en/api/router?preview=true&path=' . rawurlencode($alias), $token);
    $resolved = $response['status'] === 200 && ($response['body']['entity']['uuid'] ?? NULL) === $node->uuid();
    $this->assertSame($expected === 200, $resolved, "Router resolves the node, $case: " . substr($response['raw'], 0, 300));
  }

}
