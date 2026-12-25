<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Crypt;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Site\Settings;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Limits password reset and registration requests sent through JSON:API.
 *
 * Applies to the routes of jsonapi_user_resources:
 * - jsonapi_user_resources.password_reset (POST /{prefix}/user/password/reset);
 * - jsonapi_user_resources.registration (POST /{prefix}/user/register).
 *
 * Each request is counted with the flood service, keyed by the account it
 * targets (the e-mail, or the name for a reset by name), lower-cased and
 * hashed. A request is counted whether the account exists or not. Over the
 * limit, the request is refused with a JSON:API 429 response and a
 * Retry-After header.
 *
 * A second count, keyed by the client IP address, is off by default. When a
 * site turns it on, it only applies to an address that Drupal can trust: a
 * reverse proxy is configured and the address comes from it, and the address
 * is not one of the servers listed in "server_addresses" (a decoupled front
 * that calls Drupal from its own server, for every visitor).
 *
 * Limits and windows are set in settings.php:
 * @code
 * $settings['vactory_decoupled_user_flood'] = [
 *   // Defaults. ip_limit is off (0) by default.
 *   'password_reset' => [
 *     'limit' => 5,
 *     'window' => 3600,
 *     'ip_limit' => 0,
 *     'ip_window' => 3600,
 *   ],
 *   'registration' => ['limit' => 5, 'window' => 3600],
 *   // Servers calling Drupal for every visitor (a decoupled front): their
 *   // address is never counted as a client IP address.
 *   'server_addresses' => ['192.0.2.10'],
 * ];
 * @endcode
 * A limit of 0 turns the matching count off. Redmine #73384.
 */
class JsonApiUserFloodSubscriber implements EventSubscriberInterface {

  /**
   * Name of the settings.php entry.
   */
  const SETTING = 'vactory_decoupled_user_flood';

  /**
   * Resources, keyed by route name.
   */
  const ROUTES = [
    'jsonapi_user_resources.password_reset' => 'password_reset',
    'jsonapi_user_resources.registration' => 'registration',
  ];

  /**
   * Default limits of each resource.
   */
  const DEFAULTS = [
    'limit' => 5,
    'window' => 3600,
    'ip_limit' => 0,
    'ip_window' => 3600,
  ];

  /**
   * The flood service.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected $flood;

  /**
   * The logger channel factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $loggerFactory;

  /**
   * The site settings.
   *
   * @var \Drupal\Core\Site\Settings
   */
  protected $settings;

  /**
   * Constructs the subscriber.
   */
  public function __construct(FloodInterface $flood, LoggerChannelFactoryInterface $logger_factory, Settings $settings) {
    $this->flood = $flood;
    $this->loggerFactory = $logger_factory;
    $this->settings = $settings;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // After routing (32) and after the reCAPTCHA check (0): a request refused
    // by the captcha is not counted.
    return [
      KernelEvents::REQUEST => ['onRequest', -10],
    ];
  }

  /**
   * Counts the request, refuses it over the limit.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException
   *   When a limit is reached.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    $resource = self::ROUTES[$request->attributes->get('_route')] ?? NULL;
    if ($resource === NULL) {
      return;
    }
    $checks = $this->checks($request, $resource);
    foreach ($checks as $check) {
      if (!$this->flood->isAllowed($check['event'], $check['limit'], $check['window'], $check['identifier'])) {
        $this->loggerFactory->get('vactory_decoupled')->warning('Too many @resource requests (@kind limit: @limit per @window seconds), request refused.', [
          '@resource' => $resource,
          '@kind' => $check['kind'],
          '@limit' => $check['limit'],
          '@window' => $check['window'],
        ]);
        throw new TooManyRequestsHttpException($check['window'], 'Too many requests. Try again later.');
      }
    }
    foreach ($checks as $check) {
      $this->flood->register($check['event'], $check['window'], $check['identifier']);
    }
  }

  /**
   * Returns the counts that apply to a request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param string $resource
   *   The resource: password_reset or registration.
   *
   * @return array[]
   *   Flood event name, limit, window, identifier and kind of each count.
   */
  protected function checks(Request $request, string $resource): array {
    $config = $this->config($resource);
    $checks = [];
    $target = $this->target($request);
    if ($target !== NULL && $config['limit'] > 0) {
      $checks[] = [
        'event' => 'vactory_decoupled.' . $resource,
        'limit' => $config['limit'],
        'window' => $config['window'],
        'identifier' => Crypt::hmacBase64($target, Settings::getHashSalt()),
        'kind' => 'account',
      ];
    }
    $ip = $config['ip_limit'] > 0 ? $this->trustedClientIp($request) : NULL;
    if ($ip !== NULL) {
      $checks[] = [
        'event' => 'vactory_decoupled.' . $resource . '_ip',
        'limit' => $config['ip_limit'],
        'window' => $config['ip_window'],
        'identifier' => $ip,
        'kind' => 'IP address',
      ];
    }
    return $checks;
  }

  /**
   * Returns the limits of a resource, settings.php over the defaults.
   *
   * @param string $resource
   *   The resource: password_reset or registration.
   *
   * @return int[]
   *   Limit, window, IP limit and IP window.
   */
  public function config(string $resource): array {
    $setting = (array) ($this->settings->get(self::SETTING, [])[$resource] ?? []);
    $config = [];
    foreach (self::DEFAULTS as $key => $default) {
      $config[$key] = max(0, (int) ($setting[$key] ?? $default));
    }
    // A window of 0 would never expire the count.
    $config['window'] = $config['window'] ?: self::DEFAULTS['window'];
    $config['ip_window'] = $config['ip_window'] ?: self::DEFAULTS['ip_window'];
    return $config;
  }

  /**
   * Returns the account targeted by the request, normalized.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string|null
   *   "name:" or "mail:" followed by the lower-cased value, NULL if the
   *   request names no account. The name is used first, as the resources do.
   */
  protected function target(Request $request): ?string {
    $attributes = Json::decode((string) $request->getContent())['data']['attributes'] ?? NULL;
    if (!is_array($attributes)) {
      return NULL;
    }
    $targets = [];
    foreach (['mail', 'name'] as $key) {
      $value = $attributes[$key] ?? NULL;
      if (is_string($value) && trim($value) !== '') {
        $targets[$key] = $key . ':' . mb_strtolower(trim($value));
      }
    }
    $route = $request->attributes->get('_route');
    // The reset resource looks the account up by name first, registration
    // creates the account of the e-mail.
    $order = $route === 'jsonapi_user_resources.password_reset' ? ['name', 'mail'] : ['mail', 'name'];
    foreach ($order as $key) {
      if (isset($targets[$key])) {
        return $targets[$key];
      }
    }
    return NULL;
  }

  /**
   * Returns the client IP address if it can be trusted.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   *
   * @return string|null
   *   The address given by a configured reverse proxy, NULL when there is no
   *   reverse proxy, when the address is the one of the direct peer (no
   *   forwarded address), of a proxy, or of a listed server.
   */
  public function trustedClientIp(Request $request): ?string {
    if (!$this->settings->get('reverse_proxy', FALSE)) {
      return NULL;
    }
    $ip = $request->getClientIp();
    $excluded = array_merge(
      [$request->server->get('REMOTE_ADDR')],
      (array) $this->settings->get('reverse_proxy_addresses', []),
      (array) ($this->settings->get(self::SETTING, [])['server_addresses'] ?? [])
    );
    return $ip && !in_array($ip, $excluded, TRUE) ? $ip : NULL;
  }

}
