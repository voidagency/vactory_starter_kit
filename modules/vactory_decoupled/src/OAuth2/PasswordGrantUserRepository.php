<?php

namespace Drupal\vactory_decoupled\OAuth2;

use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\user\UserInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;

/**
 * User repository of the password grant, with the rules of the API login.
 *
 * Decorates simple_oauth_password_grant.repositories.user, so the rules apply
 * to every password login: /oauth/token and the login route of the front.
 * An account refused by PasswordLoginPolicy (excluded role, second factor
 * required) gets no token: the grant answers as for a wrong password
 * (invalid_grant), so the answer does not tell whether the password was
 * right. The log line names no account.
 *
 * A refused account is sent to the decorated repository with a password that
 * never matches: its flood control counts the attempt as a failure, with its
 * own identifier, never clears the count, and blocks the account like after
 * wrong passwords. Passing on the right password would clear the count of
 * the account before the refusal.
 *
 * Other grants (refresh_token, authorization_code, client_credentials) do
 * not use this repository.
 */
class PasswordGrantUserRepository implements UserRepositoryInterface {

  /**
   * Password given to the decorated repository for a refused account.
   *
   * Empty: the user.auth service never authenticates an empty password.
   */
  private const NO_PASSWORD = '';

  /**
   * Constructs the decorator.
   */
  public function __construct(
    protected UserRepositoryInterface $inner,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PasswordLoginPolicy $policy,
    protected LoggerChannelFactoryInterface $loggerFactory,
    protected EntityFieldManagerInterface $entityFieldManager,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getUserEntityByUserCredentials($username, $password, $grantType, ClientEntityInterface $clientEntity): ?UserEntityInterface {
    $account = $this->loginAccount((string) $username);
    if ($account && $this->refused($account)) {
      return $this->countFailure($username, $grantType, $clientEntity);
    }
    $user = $this->inner->getUserEntityByUserCredentials($username, $password, $grantType, $clientEntity);
    if (!$user) {
      return NULL;
    }
    // Account found only by the decorated repository (another lookup).
    /** @var \Drupal\user\UserInterface|null $account */
    $account = $this->entityTypeManager->getStorage('user')->load($user->getIdentifier());
    if ($account && $this->refused($account)) {
      return $this->countFailure($username, $grantType, $clientEntity);
    }
    return $user;
  }

  /**
   * Whether the policy refuses the account; logs the refusal, not the account.
   */
  protected function refused(UserInterface $account): bool {
    $refusal = $this->policy->refusal($account);
    if ($refusal === NULL) {
      return FALSE;
    }
    $this->loggerFactory->get('vactory_decoupled')->notice('Password grant refused: @reason.', ['@reason' => $refusal]);
    return TRUE;
  }

  /**
   * Counts a failed login in the flood control of the decorated repository.
   *
   * @return null
   *   Always NULL: no user.
   *
   * @throws \League\OAuth2\Server\Exception\OAuthServerException
   *   The flood answer of the decorated repository, once blocked.
   */
  protected function countFailure($username, $grantType, ClientEntityInterface $clientEntity) {
    $this->inner->getUserEntityByUserCredentials($username, self::NO_PASSWORD, $grantType, $clientEntity);
    return NULL;
  }

  /**
   * The active account of a login, looked up as simple_oauth_password_grant.
   *
   * By email when the name holds an "@", then by name; then, when user
   * accounts have the field of vactory_phone_auth_decoupled, by phone number
   * (exactly one account).
   */
  protected function loginAccount(string $username): ?UserInterface {
    if ($username === '') {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('user');
    $properties = str_contains($username, '@') ? ['mail', 'name'] : ['name'];
    foreach ($properties as $property) {
      $accounts = $storage->loadByProperties([$property => $username, 'status' => 1]);
      if ($accounts) {
        return reset($accounts);
      }
    }
    if (!is_numeric($username) || !isset($this->entityFieldManager->getFieldStorageDefinitions('user')['field_telephone'])) {
      return NULL;
    }
    $accounts = $storage->loadByProperties(['field_telephone' => $username, 'status' => 1]);
    return count($accounts) === 1 ? reset($accounts) : NULL;
  }

}
