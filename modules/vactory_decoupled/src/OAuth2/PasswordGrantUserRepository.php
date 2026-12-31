<?php

namespace Drupal\vactory_decoupled\OAuth2;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;

/**
 * User repository of the password grant, with the rules of the API login.
 *
 * Decorates simple_oauth_password_grant.repositories.user, so the rules apply
 * to every password login: /oauth/token and the login route of the front.
 * The decorated repository checks the password, the flood control and the
 * account status first. Then an account refused by PasswordLoginPolicy
 * (excluded role, second factor required) gets no token: the grant answers
 * as for a wrong password (invalid_grant), so the answer does not tell
 * whether the password was right. The log line names no account.
 *
 * Other grants (refresh_token, authorization_code, client_credentials) do
 * not use this repository.
 */
class PasswordGrantUserRepository implements UserRepositoryInterface {

  /**
   * Constructs the decorator.
   */
  public function __construct(
    protected UserRepositoryInterface $inner,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected PasswordLoginPolicy $policy,
    protected LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getUserEntityByUserCredentials($username, $password, $grantType, ClientEntityInterface $clientEntity): ?UserEntityInterface {
    $user = $this->inner->getUserEntityByUserCredentials($username, $password, $grantType, $clientEntity);
    if (!$user) {
      return NULL;
    }
    /** @var \Drupal\user\UserInterface|null $account */
    $account = $this->entityTypeManager->getStorage('user')->load($user->getIdentifier());
    $refusal = $account ? $this->policy->refusal($account) : NULL;
    if ($refusal === NULL) {
      return $user;
    }
    $this->loggerFactory->get('vactory_decoupled')->notice('Password grant refused: @reason.', ['@reason' => $refusal]);
    return NULL;
  }

}
