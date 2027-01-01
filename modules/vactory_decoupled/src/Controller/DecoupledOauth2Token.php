<?php

namespace Drupal\vactory_decoupled\Controller;

use Drupal\simple_oauth\Controller\Oauth2Token;
use Drupal\user\UserInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Get oauth2 token.
 *
 * @package Drupal\vactory_decoupled\Controller
 */
class DecoupledOauth2Token extends Oauth2Token {

  /**
   * User flood control.
   *
   * @var \Drupal\user\UserFloodControl
   */
  protected $flood;

  /**
   * Config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * Password hashing service.
   *
   * @var \Drupal\Core\Password\PasswordInterface
   */
  protected $password;

  /**
   * Rules of the login by the API (excluded roles, second factor).
   *
   * @var \Drupal\vactory_decoupled\OAuth2\PasswordLoginPolicy
   */
  protected $loginPolicy;

  /**
   * {@inheritdoc}
   *
   * The constructor of simple_oauth's controller (autowired) is kept; the
   * services of the login checks are set here.
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->flood = $container->get('user.flood_control');
    $instance->configFactory = $container->get('config.factory');
    $instance->entityTypeManager = $container->get('entity_type.manager');
    $instance->moduleHandler = $container->get('module_handler');
    $instance->password = $container->get('password');
    $instance->loginPolicy = $container->get('vactory_decoupled.password_login_policy');
    return $instance;
  }

  /**
   * Processes POST requests to /oauth/token.
   */
  public function token(Request $request): ResponseInterface {
    $body = $request->request->all();
    $password_login = !empty($body['username']) && !empty($body['password']);
    $refusal = $password_login ? $this->refusalBeforeGrant($body) : NULL;
    if ($refusal) {
      return $this->httpMessageFactory->createResponse($refusal);
    }
    $response = parent::token($request);
    if ($password_login) {
      $refusal = $this->checkLogin($body, $response);
      if ($refusal) {
        $response = $this->httpMessageFactory->createResponse($refusal);
      }
    }
    return $response;
  }

  /**
   * Refusal of a password login decided before its password is checked.
   *
   * The flood control comes first, for every account: a flooded account gets
   * the same answer whatever the password. Then an account with a role
   * excluded from the front login, by name or by email, is refused, and told
   * so only with its right password, like a blocked account (Redmine #71357).
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   The refusal (flooded account or excluded role), or NULL.
   */
  protected function refusalBeforeGrant(array $body): ?JsonResponse {
    $username = (string) $body['username'];
    $account = $this->loginAccount($username);
    $identifier = $account ? (string) $account->id() : $this->unknownAccountIdentifier($username);
    return $this->floodRefusal($identifier) ?? $this->excludedRoleRefusal($account, (string) $body['password']);
  }

  /**
   * Checks the account of a password login and records its result.
   *
   * Called after refusalBeforeGrant() (flood control, excluded roles). An
   * unknown account, a blocked account and an active account get the same
   * answer for a wrong password, and the same flood control (Redmine
   * #71357). A blocked account is told so only with its right password. A
   * successful login clears the failures counted on its account.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   The refusal (blocked account), or NULL.
   */
  protected function checkLogin(array $body, ResponseInterface $response): ?JsonResponse {
    $username = (string) $body['username'];
    $account = $this->loginAccount($username);
    $identifier = $account ? (string) $account->id() : $this->unknownAccountIdentifier($username);
    if ($response->getStatusCode() === 200) {
      $this->logAuthSuccess($body);
      // Like the login form of core: the failures of the account no longer
      // count once it logs in (Redmine #73639).
      $this->flood->clear('user.failed_login_user', $identifier);
      return NULL;
    }
    $refusal = $this->blockedRefusal($account, (string) $body['password']);
    if (!$refusal) {
      $this->logAuthFailure($body);
      $limits = $this->floodLimits();
      $this->flood->register('user.failed_login_user', $limits['user_window'], $identifier);
      $this->flood->register('user.failed_login_ip', $limits['ip_window']);
    }
    return $refusal;
  }

  /**
   * Response refusing a blocked account given its right password, or NULL.
   */
  protected function blockedRefusal(?UserInterface $account, string $password): ?JsonResponse {
    if (!$account || !$account->isBlocked() || !$this->password->check($password, (string) $account->getPassword())) {
      return NULL;
    }
    return new JsonResponse([
      'error' => 'account_blocked',
      'message' => 'This account is blocked. Please contact the administrator.',
    ], 403);
  }

  /**
   * Response refusing an account with a role excluded from the front login.
   *
   * Setting auth_roles_excluded of vactory_decoupled.settings, read by
   * PasswordLoginPolicy, which the password grant applies too (/oauth/token,
   * Redmine #73600). Only with the right password: with a wrong one, the
   * login goes on and fails like that of any account, and is counted by the
   * flood control.
   */
  protected function excludedRoleRefusal(?UserInterface $account, string $password): ?JsonResponse {
    if (!$account || !$this->loginPolicy->hasExcludedRole($account) || !$this->password->check($password, (string) $account->getPassword())) {
      return NULL;
    }
    return new JsonResponse([
      'error' => 'auth_access_limit',
      'message' => 'Access denied',
    ], 403);
  }

  /**
   * Flood identifier of a login name that has no account.
   *
   * Failures on such a name are counted like those on an account, so that
   * the flood answer does not tell which names have one. No "-" in the
   * identifier: flood_control reads "<uid>-<ip>" as an account.
   */
  protected function unknownAccountIdentifier(string $username): string {
    return 'name:' . hash('sha256', mb_strtolower(trim($username)));
  }

  /**
   * The account of a login, by name or (with an "@") by email.
   */
  protected function loginAccount(string $username): ?UserInterface {
    $property = str_contains($username, '@') ? 'mail' : 'name';
    $accounts = $this->entityTypeManager->getStorage('user')->loadByProperties([$property => $username]);
    return reset($accounts) ?: NULL;
  }

  /**
   * Response refusing a flooded login, or NULL.
   *
   * @param string $identifier
   *   Flood identifier: the uid, or that of an unknown name.
   */
  protected function floodRefusal(string $identifier): ?JsonResponse {
    $limits = $this->floodLimits();
    $allowed_ip = $this->flood->isAllowed('user.failed_login_ip', $limits['ip_limit'], $limits['ip_window']);
    $allowed_user = $this->flood->isAllowed('user.failed_login_user', $limits['user_limit'], $limits['user_window'], $identifier);
    if ($allowed_ip && $allowed_user) {
      return NULL;
    }
    $display = $this->configFactory->get('vactory_flood_control.settings')->get('flood_message_display') ?? FALSE;
    $message = 'The account information provided was invalid.';
    if ($display) {
      $message = $allowed_ip
        ? sprintf('There have been more than %s failed login attempts for this account. It is temporarily blocked. Try again later or request a new password.', $limits['user_limit'])
        : "Trop d'échecs de connexion à partir de votre adresse IP. Cette adresse IP est temporairement bloquée. Réessayer ultérieurement";
    }
    return new JsonResponse(['error' => 'flood_control_error', 'message' => $message], 400);
  }

  /**
   * Flood limits of user.flood (core config, edited by flood_control).
   *
   * Read whether flood_control is enabled or not: without it, the limits
   * were NULL and every password login was refused as flooded.
   *
   * @return array
   *   Keys user_limit, user_window, ip_limit, ip_window.
   */
  protected function floodLimits(): array {
    $flood = $this->configFactory->get('user.flood');
    return [
      'user_limit' => $flood->get('user_limit') ?? 5,
      'user_window' => $flood->get('user_window') ?? 300,
      'ip_limit' => $flood->get('ip_limit') ?? 50,
      'ip_window' => $flood->get('ip_window') ?? 3600,
    ];
  }

  /**
   * Log authentication failures.
   */
  protected function logAuthFailure($body) {
    if (\Drupal::moduleHandler()->moduleExists('vactory_security_review')) {
      $is_failed_login_log_enabled = \Drupal::config('security_review.checks')->get('log_failed_auth');
      $ip = \Drupal::request()->getClientIp();
      if ($is_failed_login_log_enabled) {
        \Drupal::logger('user')->info("Login attempt failed from: <br>IP: {$ip}<br>Username: {$body['username']}");
      }
    }
  }

  /**
   * Log authentication success.
   */
  protected function logAuthSuccess($body) {
    if (\Drupal::moduleHandler()->moduleExists('vactory_security_review')) {
      // Same setting as logAuthFailure(): "log_failed_auth" in
      // vactory_security_review settings.
      $is_auth_log_enabled = \Drupal::config('security_review.checks')->get('log_failed_auth');
      if ($is_auth_log_enabled) {
        \Drupal::logger('user')->info("Session opened for {$body['username']} via Oauth2");
      }
    }
  }

}
