<?php

declare(strict_types=1);

namespace Drupal\vactory_decoupled;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\vactory_decoupled\EventSubscriber\JsonApiUserFloodSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RequestStack;

/**
 * Limit of failed attempts of a route that checks a one-time login code.
 *
 * Flood event names of their own, so that failures here and failed logins
 * do not add up. Two modes:
 * - route called by the browser of the visitor: same limits and same logic
 *   as the login of core (UserLoginForm, UserAuthenticationController):
 *   failures by client IP address (user.flood ip_limit per ip_window) and by
 *   account (user.flood user_limit per user_window, keyed by the account id,
 *   or by the account id and the client IP address unless user.flood
 *   uid_only is set);
 * - route called by the server of a decoupled front, for all its visitors
 *   ($resource given): failures by account only (user.flood user_limit per
 *   user_window, keyed by the account id). The count by IP address follows
 *   the rule of the password reset limit: off by default, set by
 *   $settings['vactory_decoupled_user_flood'][$resource] (ip_limit,
 *   ip_window), and only for a trusted visitor address (see
 *   JsonApiUserFloodSubscriber::trustedClientIp()).
 * The account is the one named by the request, whether it exists or not, so
 * that the limit does not tell which accounts exist. A success clears the
 * failures of the account. Every refusal is logged in the vactory_decoupled
 * channel with the account id and the client IP address, never the code.
 *
 * Redmine #73457.
 */
final class OneTimeCodeFlood {

  /**
   * Limits of core when user.flood has no value.
   */
  private const DEFAULTS = [
    'ip_limit' => 50,
    'ip_window' => 3600,
    'user_limit' => 5,
    'user_window' => 21600,
  ];

  /**
   * Constructs the limit of a route.
   *
   * @param \Drupal\Core\Flood\FloodInterface $flood
   *   The flood service.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Symfony\Component\HttpFoundation\RequestStack $requestStack
   *   The request stack.
   * @param \Psr\Log\LoggerInterface $logger
   *   The vactory_decoupled logger channel.
   * @param string $event
   *   Flood event name of the route; "_ip" is added for the count by address.
   * @param string $label
   *   Name of the operation in the log messages.
   * @param \Drupal\vactory_decoupled\EventSubscriber\JsonApiUserFloodSubscriber|null $userFlood
   *   For a route called by the server of a front: the password reset limit,
   *   which tells the trusted visitor address and the IP limit.
   * @param string|null $resource
   *   For a route called by the server of a front: its key in
   *   $settings['vactory_decoupled_user_flood'].
   */
  public function __construct(
    private readonly FloodInterface $flood,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly RequestStack $requestStack,
    private readonly LoggerInterface $logger,
    private readonly string $event,
    private readonly string $label,
    private readonly ?JsonApiUserFloodSubscriber $userFlood = NULL,
    private readonly ?string $resource = NULL,
  ) {}

  /**
   * Creates the limit of a route from the container.
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The container.
   * @param string $event
   *   Flood event name of the route.
   * @param string $label
   *   Name of the operation in the log messages.
   * @param string|null $resource
   *   For a route called by the server of a front, its key in
   *   $settings['vactory_decoupled_user_flood']; NULL for a route called by
   *   the browser.
   */
  public static function create(ContainerInterface $container, string $event, string $label, ?string $resource = NULL): self {
    return new self(
      $container->get('flood'),
      $container->get('config.factory'),
      $container->get('request_stack'),
      $container->get('logger.factory')->get('vactory_decoupled'),
      $event,
      $label,
      $resource === NULL ? NULL : $container->get('vactory_decoupled.jsonapi_user_flood_subscriber'),
      $resource
    );
  }

  /**
   * Checks the limits before the code is checked.
   *
   * @param string|null $uid
   *   The account id named by the request, NULL if it names none.
   *
   * @return int|null
   *   NULL when the attempt is allowed; otherwise the window of the limit
   *   reached, in seconds (an upper bound of the wait), and the refusal is
   *   logged.
   */
  public function blockedFor(?string $uid): ?int {
    $limits = $this->limits();
    $window = NULL;
    $ip = $this->ipCount();
    if ($ip !== NULL && !$this->flood->isAllowed($this->event . '_ip', $ip['limit'], $ip['window'], $ip['identifier'])) {
      $window = $ip['window'];
    }
    elseif ($uid !== NULL && !$this->flood->isAllowed($this->event, $limits['user_limit'], $limits['user_window'], $this->identifier($uid))) {
      $window = $limits['user_window'];
    }
    if ($window !== NULL) {
      $this->log($uid, 'too many failed attempts');
    }
    return $window;
  }

  /**
   * Records a refused attempt and logs it.
   *
   * @param string|null $uid
   *   The account id named by the request, NULL if it names none.
   * @param string $reason
   *   Why the attempt is refused, for the log: never the code.
   */
  public function registerFailure(?string $uid, string $reason): void {
    $limits = $this->limits();
    $ip = $this->ipCount();
    if ($ip !== NULL) {
      $this->flood->register($this->event . '_ip', $ip['window'], $ip['identifier']);
    }
    if ($uid !== NULL) {
      $this->flood->register($this->event, $limits['user_window'], $this->identifier($uid));
    }
    $this->log($uid, $reason);
  }

  /**
   * Clears the failures of an account after a success.
   */
  public function clear(string $uid): void {
    $this->flood->clear($this->event, $this->identifier($uid));
  }

  /**
   * Flood identifier of an account.
   *
   * As core's login for a route called by the browser; the account id only
   * for a route called by the server of a front.
   */
  private function identifier(string $uid): string {
    if ($this->resource !== NULL || $this->configFactory->get('user.flood')->get('uid_only')) {
      return $uid;
    }
    return $uid . '-' . $this->clientIp();
  }

  /**
   * The count by IP address that applies to the current request.
   *
   * @return array|null
   *   Keys identifier, limit and window; NULL when no address is counted.
   */
  private function ipCount(): ?array {
    if ($this->resource === NULL) {
      $limits = $this->limits();
      return [
        'identifier' => $this->clientIp(),
        'limit' => $limits['ip_limit'],
        'window' => $limits['ip_window'],
      ];
    }
    $config = $this->userFlood->config($this->resource);
    $request = $this->requestStack->getCurrentRequest();
    $ip = $config['ip_limit'] > 0 && $request ? $this->userFlood->trustedClientIp($request) : NULL;
    if ($ip === NULL) {
      return NULL;
    }
    return [
      'identifier' => $ip,
      'limit' => $config['ip_limit'],
      'window' => $config['ip_window'],
    ];
  }

  /**
   * Limits of user.flood, with the defaults of core.
   *
   * @return int[]
   *   Keys ip_limit, ip_window, user_limit, user_window.
   */
  private function limits(): array {
    $config = $this->configFactory->get('user.flood');
    $limits = [];
    foreach (self::DEFAULTS as $key => $default) {
      $limits[$key] = (int) ($config->get($key) ?? $default);
    }
    return $limits;
  }

  /**
   * Logs a refusal with the account id and the client IP address.
   */
  private function log(?string $uid, string $reason): void {
    $this->logger->warning('@operation refused for account @uid from @ip: @reason.', [
      '@operation' => $this->label,
      '@uid' => $uid ?? '-',
      '@ip' => $this->clientIp(),
      '@reason' => $reason,
    ]);
  }

  /**
   * The client IP address of the current request.
   */
  private function clientIp(): string {
    return (string) $this->requestStack->getCurrentRequest()?->getClientIp();
  }

}
