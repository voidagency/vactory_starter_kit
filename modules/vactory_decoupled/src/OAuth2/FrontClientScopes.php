<?php

namespace Drupal\vactory_decoupled\OAuth2;

use Drupal\consumers\Entity\ConsumerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Entity\Oauth2ScopeEntityInterface;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Plugin\Oauth2GrantManager;

/**
 * Role scopes of a front client (Redmine #73254).
 *
 * The front asks for its tokens with the password grant, without scope:
 * UserGrantScopeRepository gives them the "authenticated" scope and the
 * default scopes of the client. An editor logged in through the front only
 * gets the permissions of their roles (drafts, reserved content) when the
 * client has these roles as default scopes. A role scope never gives a token
 * more than its user has: simple_oauth 6 intersects the roles of the scopes
 * with those of the user.
 */
class FrontClientScopes {

  /**
   * Editorial roles shipped by the profile.
   */
  public const EDITORIAL_ROLES = [
    'administrator',
    'master',
    'super_administrator',
    'webmaster',
  ];

  /**
   * Grants that issue a token to a client, not to a user.
   */
  private const CLIENT_GRANTS = [
    'client_credentials',
    'authorization_code',
    'implicit',
  ];

  /**
   * Constructs a FrontClientScopes object.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {}

  /**
   * Returns the editorial roles shipped by the profile that exist.
   *
   * @return string[]
   *   Role ids.
   */
  public function editorialRoles(): array {
    $roles = $this->entityTypeManager->getStorage('user_role')->loadMultiple(self::EDITORIAL_ROLES);
    return array_values(array_intersect(self::EDITORIAL_ROLES, array_keys($roles)));
  }

  /**
   * Loads a client by its entity id or its client_id.
   */
  public function loadClient(string $id): ?ConsumerInterface {
    $storage = $this->entityTypeManager->getStorage('consumer');
    if (ctype_digit($id) && ($consumer = $storage->load($id))) {
      return $consumer;
    }
    $consumers = $storage->loadByProperties(['client_id' => $id]);
    return $consumers ? reset($consumers) : NULL;
  }

  /**
   * Gives the scopes of roles to a client, as default scopes.
   *
   * Creates the missing role scopes (same id as the role, as
   * simple_oauth_update_8604() does), opens them to the user grants, and adds
   * them to the default scopes of the client, keeping the others. Running it
   * again changes nothing.
   *
   * @param \Drupal\consumers\Entity\ConsumerInterface $consumer
   *   The client.
   * @param string[] $roles
   *   Role ids.
   *
   * @return array
   *   Role ids, keyed by what was done: 'created' (scope created), 'opened'
   *   (scope opened to the user grants), 'added' (default scope added to the
   *   client).
   *
   * @throws \InvalidArgumentException
   *   When a role does not exist, is anonymous, or has a scope of the same
   *   name that is not the scope of this role.
   */
  public function apply(ConsumerInterface $consumer, array $roles): array {
    $scopes = [];
    foreach ($roles as $role) {
      $scopes[$role] = $this->roleScope($role);
    }
    $done = ['created' => [], 'opened' => [], 'added' => []];
    foreach ($scopes as $role => $scope) {
      if (!$scope) {
        $scope = $this->createRoleScope($role);
        $done['created'][] = $role;
      }
      if ($this->openToUserGrants($scope)) {
        $done['opened'][] = $role;
      }
      $scopes[$role] = $scope;
    }
    $field = $consumer->get('scopes');
    $current = array_column($field->getValue(), 'scope_id');
    foreach ($scopes as $role => $scope) {
      if (!in_array($scope->id(), $current, TRUE)) {
        $field->appendItem(['scope_id' => $scope->id()]);
        $done['added'][] = $role;
      }
    }
    if ($done['added']) {
      $consumer->save();
    }
    return $done;
  }

  /**
   * Enables the user grants on a scope.
   *
   * @return bool
   *   TRUE when the scope was changed.
   */
  public function openToUserGrants(Oauth2ScopeEntityInterface $scope): bool {
    $grant_types = $scope->getGrantTypes();
    $missing = array_filter(self::userGrants(), static fn($grant) => empty($grant_types[$grant]['status']));
    if (!$missing) {
      return FALSE;
    }
    foreach ($missing as $grant) {
      $grant_types[$grant] = ['status' => TRUE];
    }
    $scope->set('grant_types', $grant_types)->save();
    return TRUE;
  }

  /**
   * Returns the grants that issue a token to a user.
   *
   * @return string[]
   *   Grant plugin ids: password, refresh_token, apikey...
   */
  public static function userGrants(): array {
    return array_values(array_diff(
      array_keys(Oauth2GrantManager::getAvailablePluginsAsOptions()),
      self::CLIENT_GRANTS,
    ));
  }

  /**
   * Returns the scope of a role, NULL when it does not exist yet.
   *
   * @throws \InvalidArgumentException
   *   See apply().
   */
  protected function roleScope(string $role): ?Oauth2ScopeEntityInterface {
    if ($role === AccountInterface::ANONYMOUS_ROLE || !$this->entityTypeManager->getStorage('user_role')->load($role)) {
      throw new \InvalidArgumentException(sprintf('Unknown role: %s.', $role));
    }
    $scopes = $this->entityTypeManager->getStorage('oauth2_scope')->loadByProperties(['name' => $role]);
    $scope = $scopes ? reset($scopes) : NULL;
    if ($scope && ($scope->get('granularity_id') !== Oauth2ScopeInterface::GRANULARITY_ROLE
      || ($scope->get('granularity_configuration')[Oauth2ScopeInterface::GRANULARITY_ROLE] ?? NULL) !== $role)) {
      throw new \InvalidArgumentException(sprintf('The scope %s does not give the role %s: left as it is.', $role, $role));
    }
    return $scope;
  }

  /**
   * Creates the scope of a role, as simple_oauth_update_8604() does.
   */
  protected function createRoleScope(string $role): Oauth2ScopeEntityInterface {
    $label = $this->entityTypeManager->getStorage('user_role')->load($role)->label();
    $scope = Oauth2Scope::create([
      'name' => $role,
      'description' => $label,
      'grant_types' => [
        'authorization_code' => ['status' => TRUE],
        'client_credentials' => ['status' => TRUE],
        'refresh_token' => ['status' => TRUE],
      ],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [
        Oauth2ScopeInterface::GRANULARITY_ROLE => $role,
      ],
    ]);
    $scope->save();
    return $scope;
  }

}
