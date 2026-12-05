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
    return $instance;
  }

  /**
   * Processes POST requests to /oauth/token.
   */
  public function token(Request $request): ResponseInterface {
    $response = parent::token($request);
    $body = $request->request->all();
    if (!empty($body['username']) && !empty($body['password'])) {
      $refusal = $this->checkLogin($body, $response);
      if ($refusal) {
        $response = $this->httpMessageFactory->createResponse($refusal);
      }
    }
    return $response;
  }

  /**
   * Checks the account of a password login and records its result.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse|null
   *   The refusal (blocked or flooded account), or NULL.
   */
  protected function checkLogin(array $body, ResponseInterface $response): ?JsonResponse {
    $account = $this->loginAccount((string) $body['username']);
    if (!$account) {
      $this->logAuthFailure($body);
      return NULL;
    }
    $refusal = $this->accountRefusal($account);
    if (!$refusal) {
      $this->recordResult($body, $account, $response);
    }
    return $refusal;
  }

  /**
   * Logs the result of a login and counts a failure for the flood control.
   */
  protected function recordResult(array $body, UserInterface $account, ResponseInterface $response): void {
    if ($response->getStatusCode() === 200) {
      $this->logAuthSuccess($body);
      return;
    }
    $this->logAuthFailure($body);
    $limits = $this->floodLimits();
    $this->flood->register('user.failed_login_user', $limits['user_window'], $account->id());
    $this->flood->register('user.failed_login_ip', $limits['ip_window']);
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
   * Response refusing a blocked or flooded account, or NULL.
   */
  protected function accountRefusal(UserInterface $account): ?JsonResponse {
    if ($account->isBlocked()) {
      return new JsonResponse([
        'error' => 'account_blocked',
        'message' => 'This account is blocked. Please contact the administrator.',
      ], 403);
    }
    $limits = $this->floodLimits();
    $allowed_ip = $this->flood->isAllowed('user.failed_login_ip', $limits['ip_limit'], $limits['ip_window']);
    $allowed_user = $this->flood->isAllowed('user.failed_login_user', $limits['user_limit'], $limits['user_window'], $account->id());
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
   * Flood limits of user.flood (set only when flood_control is enabled).
   *
   * @return array
   *   Keys user_limit, user_window, ip_limit, ip_window.
   */
  protected function floodLimits(): array {
    if (!$this->moduleHandler->moduleExists('flood_control')) {
      return ['user_limit' => NULL, 'user_window' => NULL, 'ip_limit' => NULL, 'ip_window' => NULL];
    }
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
