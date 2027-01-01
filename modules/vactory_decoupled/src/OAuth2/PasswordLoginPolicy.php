<?php

namespace Drupal\vactory_decoupled\OAuth2;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\user\UserDataInterface;
use Drupal\user\UserInterface;

/**
 * Which accounts may get a token with their password alone.
 *
 * Shared by the password grant (PasswordGrantUserRepository) and the login
 * route of the front (DecoupledOauth2Token). An account is refused when:
 * - it has a role excluded from the login by the API (setting
 *   auth_roles_excluded of vactory_decoupled.settings);
 * - the tfa module asks it for a second factor at login: tfa enabled with a
 *   validation plugin, and the account has set up its second factor or has
 *   one of the roles required by tfa. Same rule as
 *   \Drupal\tfa\TfaLoginContextTrait::isTfaDisabled(). A password alone is
 *   not enough for such an account (Redmine #73600).
 */
class PasswordLoginPolicy {

  /**
   * Refusal reason: role excluded from the login by the API.
   */
  public const EXCLUDED_ROLE = 'excluded_role';

  /**
   * Refusal reason: the account must give a second factor.
   */
  public const SECOND_FACTOR = 'second_factor';

  /**
   * Constructs the policy.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected ModuleHandlerInterface $moduleHandler,
    protected UserDataInterface $userData,
  ) {}

  /**
   * Why a password alone gets no token for this account, or NULL.
   *
   * @return string|null
   *   self::EXCLUDED_ROLE, self::SECOND_FACTOR, or NULL when allowed.
   */
  public function refusal(UserInterface $account): ?string {
    if ($this->hasExcludedRole($account)) {
      return self::EXCLUDED_ROLE;
    }
    return $this->requiresSecondFactor($account) ? self::SECOND_FACTOR : NULL;
  }

  /**
   * Whether the account has a role excluded from the login by the API.
   */
  public function hasExcludedRole(UserInterface $account): bool {
    $excluded = $this->configFactory->get('vactory_decoupled.settings')->get('auth_roles_excluded') ?? [];
    return (bool) array_intersect($account->getRoles(), $excluded);
  }

  /**
   * Whether tfa asks this account for a second factor at login.
   */
  public function requiresSecondFactor(UserInterface $account): bool {
    if (!$this->moduleHandler->moduleExists('tfa')) {
      return FALSE;
    }
    $settings = $this->configFactory->get('tfa.settings');
    if (!$settings->get('enabled') || empty($settings->get('default_validation_plugin'))) {
      return FALSE;
    }
    $data = $this->userData->get('tfa', (int) $account->id(), 'tfa_user_settings');
    if (is_array($data) && !empty($data['status']) && !empty($data['data']['plugins'])) {
      return TRUE;
    }
    $required = array_filter($settings->get('required_roles') ?? []);
    return (bool) array_intersect($required, $account->getRoles());
  }

}
