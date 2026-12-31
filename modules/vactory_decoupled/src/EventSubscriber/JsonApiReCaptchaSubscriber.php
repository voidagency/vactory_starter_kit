<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Core\Logger\LoggerChannelFactory;
use Drupal\jsonapi\JsonApiResource\ErrorCollection;
use Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\NullIncludedData;
use Drupal\jsonapi\ResourceResponse;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Route;
use ReCaptcha\ReCaptcha;
use Drupal\vactory_decoupled\ReCaptcha\RequestMethod\SafeDrupal8Post;
use GuzzleHttp\ClientInterface;
use Drupal\jsonapi\Exception\EntityAccessDeniedHttpException;

/**
 * ReCaptcha subscriber for JSON:API requests.
 *
 * @internal JSON:API maintains no PHP API. The API is the HTTP API. This class
 *   may change at any time and could break any dependencies on it.
 */
class JsonApiReCaptchaSubscriber implements EventSubscriberInterface {

  /**
   * Request attribute: the token this subscriber verified with Google.
   *
   * Set only when the token is valid. Google accepts a token once: a later
   * check of the same token in the same request reuses this result instead of
   * calling Google again. Redmine #73625.
   *
   * @see self::isVerifiedToken()
   */
  const VERIFIED_TOKEN = '_vactory_decoupled_recaptcha_verified_token';

  /**
   * The configuration factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $config;

  /**
   * Logger service.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactory
   */
  protected $logger;

  /**
   * The HTTP client used to reach the verification service.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * Constructs a new JsonapiReCaptchaSubscriber.
   */
  public function __construct(ConfigFactoryInterface $config_factory, LoggerChannelFactory $logger, ClientInterface $http_client) {
    $this->config = $config_factory;
    $this->logger = $logger;
    $this->httpClient = $http_client;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    $events = [];
    $events[KernelEvents::REQUEST][] = ['onKernelRequest'];
    return $events;
  }

  /**
   * Returns response when site is in maintenance mode and user is not exempt.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The event to process.
   */
  public function onKernelRequest(RequestEvent $event) {
    $request = $event->getRequest();

    if (strtoupper($request->getMethod()) !== "POST") {
      return;
    }

    if (!$this->isProtected($request)) {
      return;
    }

    $payload = json_decode($request->getContent(), TRUE);
    $recaptcha_token = $payload['g-recaptcha-response'] ?? $request->get('g-recaptcha-response', "");
    $isValid = $this->isValidRecaptchaToken($recaptcha_token);

    // Bail out.
    if ($isValid) {
      $request->attributes->set(self::VERIFIED_TOKEN, $recaptcha_token);
      return;
    }

    $http_exception = new EntityAccessDeniedHttpException(NULL, AccessResult::forbidden(), "/data/attributes/captcha", sprintf('The current reCaptcha challenge failed.', "captcha"));
    $document = new JsonApiDocumentTopLevel(new ErrorCollection([$http_exception]), new NullIncludedData(), new LinkCollection([]));
    $response = new ResourceResponse($document, 403, [
      'Content-Type' => 'application/vnd.api+json',
    ]);
    // Calling RequestEvent::setResponse() also stops propagation of event.
    $event->setResponse($response);
  }

  /**
   * Tells whether this subscriber verified a token in the request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param mixed $token
   *   The token to check, as posted.
   *
   * @return bool
   *   TRUE if the token is not empty and is the one this subscriber verified
   *   with Google, successfully, for this request.
   */
  public static function isVerifiedToken(Request $request, $token): bool {
    $verified = $request->attributes->get(self::VERIFIED_TOKEN);
    return is_string($token) && $token !== ''
      && is_string($verified) && hash_equals($verified, $token);
  }

  /**
   * Tells whether the request is protected (vactory_decoupled.settings:routes).
   *
   * Each line of the setting is a path or a route name. A path matches
   * without its language prefix, whatever its case and its trailing slash:
   * "/fr/api/user/user" protects /api/user/user in every language. It is
   * compared with the requested path and with the path of the matched route.
   * A line without a leading slash is a route name, compared with the matched
   * route. Redmine #73384.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request, after routing.
   *
   * @return bool
   *   TRUE if a line of the setting matches the request.
   */
  public function isProtected(Request $request): bool {
    $lines = $this->config->get('vactory_decoupled.settings')->get('routes');
    $lines = array_filter(array_map('trim', explode("\n", is_string($lines) ? $lines : '')));
    if (!$lines) {
      return FALSE;
    }
    $prefixes = $this->languagePrefixes();
    $paths = [$this->normalizePath($request->getPathInfo(), $prefixes)];
    $route = $request->attributes->get(RouteObjectInterface::ROUTE_OBJECT);
    if ($route instanceof Route) {
      $paths[] = $this->normalizePath($route->getPath(), []);
    }
    $route_name = $request->attributes->get(RouteObjectInterface::ROUTE_NAME);
    foreach ($lines as $line) {
      $matches = str_starts_with($line, '/')
        ? in_array($this->normalizePath($line, $prefixes), $paths, TRUE)
        : $line === $route_name;
      if ($matches) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns a path lower-cased, without trailing slash nor language prefix.
   *
   * @param string $path
   *   The path.
   * @param string[] $prefixes
   *   The language prefixes, lower-cased.
   *
   * @return string
   *   The normalized path.
   */
  protected function normalizePath(string $path, array $prefixes): string {
    $segments = explode('/', trim(mb_strtolower($path), '/'));
    if (count($segments) > 1 && in_array($segments[0], $prefixes, TRUE)) {
      array_shift($segments);
    }
    return '/' . implode('/', $segments);
  }

  /**
   * Returns the language prefixes of the site, lower-cased.
   *
   * @return string[]
   *   The non-empty path prefixes of language.negotiation:url.prefixes, none
   *   when languages are negotiated by domain.
   */
  protected function languagePrefixes(): array {
    $negotiation = $this->config->get('language.negotiation');
    if (($negotiation->get('url.source') ?? 'path_prefix') !== 'path_prefix') {
      return [];
    }
    $prefixes = $negotiation->get('url.prefixes') ?? [];
    return array_values(array_filter(array_map('mb_strtolower', (array) $prefixes)));
  }

  /**
   * CAPTCHA Callback; Validates the reCAPTCHA code.
   */
  private function isValidRecaptchaToken($recaptcha_token) {
    $config = $this->config->get('recaptcha.settings');

    $recaptcha_secret_key = $config->get('secret_key');
    if (empty($recaptcha_token) || empty($recaptcha_secret_key)) {
      return FALSE;
    }

    $recaptcha = new ReCaptcha($recaptcha_secret_key, new SafeDrupal8Post($this->httpClient));

    // Ensures the hostname matches. Required if "Domain Name Validation" is
    // disabled for credentials.
    if ($config->get('verify_hostname')) {
      $recaptcha->setExpectedHostname($_SERVER['SERVER_NAME']);
    }

    $resp = $recaptcha->verify(
      $recaptcha_token,
      \Drupal::request()->getClientIp()
    );

    if ($resp->isSuccess()) {
      // Verified!
      return TRUE;
    }
    else {
      $error_codes = [
        'action-mismatch' => t('Expected action did not match.'),
        'apk_package_name-mismatch' => t('Expected APK package name did not match.'),
        'bad-response' => t('Did not receive a 200 from the service.'),
        'bad-request' => t('The request is invalid or malformed.'),
        'connection-failed' => t('Could not connect to service.'),
        'invalid-input-response' => t('The response parameter is invalid or malformed.'),
        'invalid-input-secret' => t('The secret parameter is invalid or malformed.'),
        'invalid-json' => t('The json response is invalid or malformed.'),
        'missing-input-response' => t('The response parameter is missing.'),
        'missing-input-secret' => t('The secret parameter is missing.'),
        'hostname-mismatch' => t('Expected hostname did not match.'),
        'unknown-error' => t('Not a success, but no error codes received!'),
      ];
      $info_codes = [
        'challenge-timeout' => t('Challenge timeout.'),
        'score-threshold-not-met' => t('Score threshold not met.'),
        'timeout-or-duplicate' => t('The challenge response timed out or was already verified.'),
      ];
      foreach ($resp->getErrorCodes() as $code) {
        if (isset($info_codes[$code])) {
          $this->logger->get('reCAPTCHA web service')
            ->info('@info', ['@info' => $info_codes[$code]]);
        }
        else {
          if (!isset($error_codes[$code])) {
            $code = 'unknown-error';
          }
          $this->logger->get('reCAPTCHA web service')
            ->error('@error', ['@error' => $error_codes[$code]]);
        }
      }
    }
    return FALSE;
  }

}
