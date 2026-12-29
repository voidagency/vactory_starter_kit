<?php

namespace Drupal\vactory_decoupled\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Psr\Http\Message\ServerRequestInterface;
use Drupal\vactory_decoupled\OAuth2\OneTimeTokenGrant;
use Drupal\Core\Config\ConfigFactoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use League\OAuth2\Server\CryptKey;
use Drupal\Core\Site\Settings;
use Drupal\Core\File\FileSystemInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use GuzzleHttp\Psr7\Response;
use League\OAuth2\Server\Exception\OAuthServerException;
use Drupal\simple_oauth\Entities\ClientEntity;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\user\UserStorageInterface;
use Drupal\vactory_core\CoreCompat;
use Drupal\vactory_decoupled\OneTimeCodeFlood;
use Defuse\Crypto\Core;
use Symfony\Component\HttpFoundation\Request;

/**
 * Issues an OAuth token from a one-time login link (decoupled front).
 *
 * Failed attempts of /oauth/one-time-token and /oauth/one-time-token-check
 * are counted together, by account (user.flood user_limit per user_window):
 * over the limit, 429 even with a valid link. These routes are called by the
 * server of the front: the count by IP address follows the password reset
 * limit (off by default, trusted visitor address only). Redmine #73457.
 *
 * @see \Drupal\vactory_decoupled\OneTimeCodeFlood
 */
class OneTimeToken extends ControllerBase {

  /**
   * The user repository.
   *
   * @var \League\OAuth2\Server\Repositories\UserRepositoryInterface
   */
  protected $userRepository;

  /**
   * The refresh token repository.
   *
   * @var \League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface
   */
  protected $refreshTokenRepository;

  /**
   * The client repository.
   *
   * @var \League\OAuth2\Server\Repositories\ClientRepositoryInterface
   */
  protected $clientRepository;

  /**
   * The access token repository.
   *
   * @var \League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface
   */
  protected $accessTokenRepository;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Path of the private key.
   *
   * @var string
   */
  protected $privateKeyPath;

  /**
   * The file system.
   *
   * @var \Drupal\Core\File\FileSystemInterface
   */
  protected $fileSystem;

  /**
   * The user storage.
   *
   * @var \Drupal\user\UserStorageInterface
   */
  protected $userStorage;

  /**
   * The scope repository.
   *
   * @var \League\OAuth2\Server\Repositories\ScopeRepositoryInterface
   */
  protected $scopeRepository;

  /**
   * Limit of failed attempts.
   *
   * @var \Drupal\vactory_decoupled\OneTimeCodeFlood
   */
  protected $codeFlood;

  /**
   * Whether the last link checked was refused for an account without password.
   *
   * @var bool
   */
  protected $noPassword = FALSE;

  /**
   * Class constructor.
   */
  public function __construct(
    UserRepositoryInterface $user_repository,
    AccessTokenRepositoryInterface $access_token_repository,
    RefreshTokenRepositoryInterface $refresh_token_repository,
    ClientRepositoryInterface $client_repository,
    ScopeRepositoryInterface $scope_repository,
    UserStorageInterface $user_storage,
    ConfigFactoryInterface $config_factory,
  ) {
    $this->userRepository = $user_repository;
    $this->refreshTokenRepository = $refresh_token_repository;
    $this->clientRepository = $client_repository;
    $this->accessTokenRepository = $access_token_repository;
    $this->scopeRepository = $scope_repository;
    $this->userStorage = $user_storage;
    $this->configFactory = $config_factory;
    $settings = $config_factory->get('simple_oauth.settings');
    $this->setKeyPaths($settings);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = new static(
      $container->get('simple_oauth_password_grant.repositories.user'),
      $container->get('simple_oauth.repositories.access_token'),
      $container->get('simple_oauth.repositories.refresh_token'),
      $container->get('simple_oauth.repositories.client'),
      $container->get('simple_oauth.repositories.scope'),
      $container->get('entity_type.manager')->getStorage('user'),
      $container->get('config.factory')
    );
    // Set here: the constructor of projects that extend the class is kept.
    $instance->codeFlood = OneTimeCodeFlood::create($container, 'vactory_decoupled.one_time_token', 'One-time login', 'one_time_token');
    return $instance;
  }

  /**
   * Processes POST requests to /oauth/one-time-token.
   */
  public function token(ServerRequestInterface $request) {
    // Extract the grant type from the request body.
    $body = (array) $request->getParsedBody();
    $client_id = $body['client_id'] ?? NULL;
    $client_secret = $body['client_secret'] ?? NULL;
    $uid = $body['uid'] ?? NULL;
    $timestamp = $body['timestamp'] ?? NULL;
    $hash = $body['hash'] ?? NULL;
    $grant_type = 'implicit';

    // Check for client arguements.
    if (!is_string($client_id) || !is_string($client_secret) || $client_id === '' || $client_secret === '') {
      return OAuthServerException::invalidClient($request)
        ->generateHttpResponse(new Response());
    }

    $checkOneTimeLogin = $this->checkOneTimeLoginQueryParams($uid, $hash, $timestamp);

    if ($checkOneTimeLogin['status'] != 200) {
      return $this->refusalResponse($checkOneTimeLogin);
    }

    // Check if client exist.
    $drupal_client = $this->clientRepository->getClientEntity($client_id)?->getDrupalEntity();
    if (empty($drupal_client)) {
      return OAuthServerException::invalidClient($request)
        ->generateHttpResponse(new Response());
    }

    // Validate client id & secret.
    if (!$this->clientRepository->validateClient($client_id, $client_secret, $grant_type)) {
      return OAuthServerException::invalidClient($request)
        ->generateHttpResponse(new Response());
    }

    $client = new ClientEntity($drupal_client);

    // Initialize the crypto key, optionally disabling the permissions check.
    $crypt_key = new CryptKey(
      $this->fileSystem()->realpath($this->privateKeyPath),
      NULL,
      Settings::get('simple_oauth.key_permissions_check', TRUE)
    );
    $salt = Settings::getHashSalt();
    $encryptionKey = Core::ourSubstr($salt, 0, 32);

    $grant = new OneTimeTokenGrant($this->userRepository, $this->refreshTokenRepository);
    $grant->setAccessTokenRepository($this->accessTokenRepository);
    $grant->setPrivateKey($crypt_key);
    // simple_oauth 6 stores the token lifetime on the client (consumer).
    $access_ttl = $drupal_client->get('access_token_expiration')->isEmpty() ? 300 : (int) $drupal_client->get('access_token_expiration')->value;
    $accessTokenTTL = new \DateInterval(sprintf('PT%dS', $access_ttl));

    $scope = $this->scopeRepository->getScopeEntityByIdentifier("authenticated");
    [$accessToken, $refreshToken] = $grant->issueTokens($accessTokenTTL, $client, (string) $uid, [$scope]);

    $responseType = new BearerTokenResponse();
    $responseType->setPrivateKey($crypt_key);
    $responseType->setEncryptionKey($encryptionKey);

    $responseType->setAccessToken($accessToken);
    $responseType->setRefreshToken($refreshToken);
    $response = $responseType->generateHttpResponse(new Response());

    return $response;
  }

  /**
   * Set the public and private key paths.
   *
   * @param \Drupal\Core\Config\ImmutableConfig $settings
   *   The Simple OAuth settings configuration object.
   */
  protected function setKeyPaths(ImmutableConfig $settings) {
    // $this->publicKeyPath = $settings->get('public_key');
    $this->privateKeyPath = $settings->get('private_key');
  }

  /**
   * Lazy loads the file system.
   *
   * @return \Drupal\Core\File\FileSystemInterface
   *   The file system service.
   */
  protected function fileSystem(): FileSystemInterface {
    if (!isset($this->fileSystem)) {
      $this->fileSystem = \Drupal::service('file_system');
    }
    return $this->fileSystem;
  }

  // Route controller name kept: the routing of projects may reference it.
  // phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps

  /**
   * Check one time login route.
   */
  public function CheckOneTimeLogin(Request $request) {
    $uid = $request->query->get('uid');
    $timestamp = $request->query->get('timestamp');
    $hash = $request->query->get('hash');

    $check = $this->checkOneTimeLoginQueryParams($uid, $hash, $timestamp);

    if ($check['status'] != 200) {
      return $this->refusalResponse($check);
    }

    return new JsonResponse($check, 200);
  }

  // phpcs:enable

  /**
   * Check one time login query params.
   *
   * @return array
   *   Status 200; 401 with error, error_description and message; or 429 with
   *   the same keys and retry_after (seconds) when too many attempts failed.
   */
  protected function checkOneTimeLoginQueryParams($uid, $hash, $timestamp) {
    // The failures are counted by the account named, whether it exists or not.
    $named = self::isPositiveInteger($uid) ? (string) (int) $uid : NULL;
    $wait = $this->codeFlood?->blockedFor($named);
    if ($wait !== NULL) {
      $message = 'Too many failed attempts. Try again later.';
      return [
        'status' => 429,
        'error' => 'too_many_attempts',
        'error_description' => $message,
        'message' => $message,
        'retry_after' => $wait,
      ];
    }
    $error = $this->oneTimeLoginError($uid, $hash, $timestamp);
    if ($error === NULL) {
      if ($named !== NULL) {
        $this->codeFlood?->clear($named);
      }
      return ['status' => 200];
    }
    $this->codeFlood?->registerFailure($named, $this->noPassword ? 'the account has no password' : $error);
    $messages = [
      'invalid_user' => 'User authentication failed',
      'one_time_login_expired' => 'You have tried to use a one-time login link that has expired. Please request a new one using the form below.',
      'one_time_login_failed' => 'One-time-login user authentication failed',
    ];
    return [
      'status' => 401,
      'error' => $error,
      'error_description' => $messages[$error],
      'message' => $messages[$error],
    ];
  }

  /**
   * JSON response of a refused link: 401, or 429 with Retry-After.
   */
  protected function refusalResponse(array $check): JsonResponse {
    $headers = isset($check['retry_after']) ? ['Retry-After' => (string) $check['retry_after']] : [];
    unset($check['retry_after']);
    return new JsonResponse($check, (int) $check['status'], $headers);
  }

  /**
   * Returns the error code of a one-time login link, NULL when it is valid.
   *
   * @param mixed $uid
   *   The user ID of the link.
   * @param mixed $hash
   *   The hash of the link.
   * @param mixed $timestamp
   *   The timestamp of the link.
   *
   * @return string|null
   *   invalid_user, one_time_login_expired, one_time_login_failed, or NULL.
   */
  protected function oneTimeLoginError($uid, $hash, $timestamp): ?string {
    $this->noPassword = FALSE;
    // Numeric uid and timestamp, string hash.
    $user = NULL;
    if (self::isPositiveInteger($uid) && self::isPositiveInteger($timestamp) && is_string($hash) && $hash !== '') {
      /** @var \Drupal\user\UserInterface|null $user */
      $user = $this->userStorage->load($uid);
    }
    if ($user === NULL || !$user->isActive()) {
      return 'invalid_user';
    }
    $timestamp = (int) $timestamp;
    $current = \Drupal::time()->getRequestTime();
    // Time out, in seconds, until login URL expires.
    $timeout = $this->config('user.settings')->get('password_reset_timeout');
    if ($user->getLastLoginTime() && $current - $timestamp > $timeout) {
      return 'one_time_login_expired';
    }
    // An account without password has no one-time login link here: it logs in
    // another way (identity provider). Same answer as a wrong hash.
    if ((string) $user->getPassword() === '') {
      $this->noPassword = TRUE;
      return 'one_time_login_failed';
    }
    $valid = $user->isAuthenticated()
      && $timestamp >= $user->getLastLoginTime()
      && $timestamp <= $current
      && hash_equals($hash, CoreCompat::userPassRehash($user, $timestamp));
    return $valid ? NULL : 'one_time_login_failed';
  }

  /**
   * Whether a request value is a positive integer (int or digit string).
   */
  protected static function isPositiveInteger($value): bool {
    return (is_int($value) && $value > 0) || (is_string($value) && ctype_digit($value) && (int) $value > 0);
  }

}
