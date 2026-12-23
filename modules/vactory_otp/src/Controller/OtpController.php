<?php

namespace Drupal\vactory_otp\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigManager;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_core\CoreCompat;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides otp endpoints.
 */
class OtpController extends ControllerBase {

  /**
   * Time.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Otp Login Config.
   *
   * @var \Drupal\Core\Config\Config
   */
  protected $config;

  /**
   * The logger channel factory.
   *
   * @var \Drupal\Core\Logger\LoggerChannelFactoryInterface
   */
  protected $logger;

  /**
   * The flood service.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected $flood;

  /**
   * Wrong codes allowed per account, within the expiration time of a code.
   */
  const ACCOUNT_ATTEMPTS = 5;

  /**
   * Wrong codes allowed per IP address, per hour.
   */
  const IP_ATTEMPTS = 50;

  /**
   * Codes asked per login value, per hour.
   */
  const GENERATE_VALUE_REQUESTS = 5;

  /**
   * Codes asked per IP address, per hour.
   */
  const GENERATE_IP_REQUESTS = 20;

  /**
   * The expirable key-value factory: request handles.
   *
   * @var \Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface
   */
  protected $keyValueExpirable;

  /**
   * The lock backend: one validation at a time per account.
   *
   * @var \Drupal\Core\Lock\LockBackendInterface
   */
  protected $lock;

  /**
   * Constructs a new ApiFlagging object.
   */
  public function __construct(TimeInterface $time, ConfigManager $config_manager, LoggerChannelFactoryInterface $logger) {
    $this->time = $time;
    $this->config = $config_manager->getConfigFactory()->getEditable('vactory_otp.login_settings');
    $this->logger = $logger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = new static(
      $container->get('datetime.time'),
      $container->get('config.manager'),
      $container->get('logger.factory'),
    );
    $instance->flood = $container->get('flood');
    $instance->keyValueExpirable = $container->get('keyvalue.expirable');
    $instance->lock = $container->get('lock');
    return $instance;
  }

  /**
   * Generate OTP.
   *
   * Answers a request handle, in the same way for any value; the front
   * sends it back to /api/otp/validate as "uid". Validate answers the
   * account id with the one-time login.
   */
  public function generateOtp(Request $request, $value) {
    $value = trim((string) $value);
    $value_key = hash('sha256', mb_strtolower($value));
    if (!$this->flood->isAllowed('vactory_otp.generate_ip', static::GENERATE_IP_REQUESTS, 3600)
      || !$this->flood->isAllowed('vactory_otp.generate_value', static::GENERATE_VALUE_REQUESTS, 3600, $value_key)) {
      return new JsonResponse([
        'error_message' => $this->t('Too many requests, please try again later.', [], ['context' => '_FRONTEND']),
      ], 429);
    }
    $this->flood->register('vactory_otp.generate_ip', 3600);
    $this->flood->register('vactory_otp.generate_value', 3600, $value_key);

    $handle = bin2hex(random_bytes(16));
    $user = $this->loadAccount($value);
    if ($user instanceof UserInterface && $this->sendCode($user)) {
      $this->keyValueExpirable->get('vactory_otp.request')
        ->setWithExpire(hash('sha256', $handle), (int) $user->id(), max((int) $this->config->get('expiration'), 60));
    }
    return new JsonResponse([
      'uid' => $handle,
    ]);
  }

  /**
   * The only active account matching the login value, if any.
   */
  protected function loadAccount(string $value): ?UserInterface {
    $login_field = $this->config->get('login_field');
    if (!$login_field || $value === '') {
      return NULL;
    }
    $query = \Drupal::entityTypeManager()->getStorage('user')->getQuery();
    $query->accessCheck(FALSE);
    $query->condition($login_field, $value);
    $ids = $query->execute();
    if (!is_array($ids) || count($ids) !== 1) {
      return NULL;
    }
    $user = User::load(reset($ids));
    return $user instanceof UserInterface && $user->isActive() ? $user : NULL;
  }

  /**
   * Sends a code to the account and stores it; FALSE if none was sent.
   */
  protected function sendCode(UserInterface $user): bool {
    $logger = $this->logger->get('vactory_otp');
    // Cooldown between two codes of an account.
    $old_otp = json_decode((string) $user->get('otp')->value, TRUE);
    if (is_array($old_otp) && isset($old_otp['timestamp'])) {
      $cooldown = (int) \Drupal::config('vactory_otp.settings')->get('cooldown');
      if ($this->time->getRequestTime() - (int) $old_otp['timestamp'] < $cooldown) {
        $logger->info('OTP not sent to account @uid: cooldown.', ['@uid' => $user->id()]);
        return FALSE;
      }
    }
    $canal = $this->config->get('canal');
    $otp = '';
    if ($canal == 'phone') {
      $sms_phone = $user->get($this->config->get('phone_field'))->value;
      $otp = \Drupal::service('vactory_otp.send_otp')->sendSmsOtp($sms_phone);
    }
    if ($canal == 'email') {
      $email = $user->get($this->config->get('email_field'))->value;
      $otp = \Drupal::service('vactory_otp.send_otp')->sendMailOtp($email);
    }
    if (!$otp) {
      $logger->error('OTP could not be sent to account @uid.', ['@uid' => $user->id()]);
      return FALSE;
    }
    $user->set('otp', json_encode([
      'otp' => (string) $otp,
      'timestamp' => $this->time->getRequestTime(),
    ]));
    try {
      $user->save();
    }
    catch (\Exception $e) {
      $logger->error('OTP of account @uid not saved: @message', [
        '@uid' => $user->id(),
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
    // A new code comes with a new count of wrong codes.
    $this->flood->clear('vactory_otp.validate_account', (string) $user->id());
    return TRUE;
  }

  /**
   * Validate OTP.
   */
  public function validateOtp(Request $request) {
    $body = json_decode($request->getContent(), TRUE);
    $uid = is_array($body) ? $this->scalarString($body['uid'] ?? NULL) : NULL;
    $otp = is_array($body) ? $this->scalarString($body['otp'] ?? NULL) : NULL;
    // The uid and the code are strings.
    if ($uid === NULL || $otp === NULL || $otp === '') {
      return new JsonResponse([
        'message' => $this->t('error occurred'),
      ], 400);
    }
    if (preg_match('/^[0-9a-f]{32}$/', $uid)) {
      // The handle given by /api/otp/generate.
      $uid = (string) ($this->keyValueExpirable->get('vactory_otp.request')->get(hash('sha256', $uid)) ?? '');
      if ($uid === '') {
        return new JsonResponse([
          'message' => $this->t('OTP incorrect or expired'),
        ], 400);
      }
    }
    elseif (!ctype_digit($uid)) {
      return new JsonResponse([
        'message' => $this->t('error occurred'),
      ], 400);
    }

    // One validation at a time per account, so that a code is used once.
    $lock_name = 'vactory_otp.validate:' . $uid;
    if (!$this->lock->acquire($lock_name)) {
      return new JsonResponse([
        'message' => $this->t('OTP incorrect or expired'),
      ], 400);
    }
    try {
      return $this->validateLocked($uid, $otp);
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Checks the code of the account, under the lock of the account.
   */
  protected function validateLocked(string $uid, string $otp): JsonResponse {
    // Read again: another validation may have used the code.
    $user = $this->entityTypeManager()->getStorage('user')->loadUnchanged($uid);
    if (!$user instanceof UserInterface || !$user->isActive()) {
      return new JsonResponse([
        'message' => $this->t('error occurred'),
      ], 400);
    }

    $expiration = (int) $this->config->get('expiration');
    $window = max($expiration, 60);
    if (!$this->flood->isAllowed('vactory_otp.validate_ip', static::IP_ATTEMPTS, 3600)
      || !$this->flood->isAllowed('vactory_otp.validate_account', static::ACCOUNT_ATTEMPTS, $window, $uid)) {
      // The code of the account can no longer be used: a new one is needed.
      $this->clearCode($user);
      return new JsonResponse([
        'message' => $this->t('Too many attempts, please request a new code.', [], ['context' => '_FRONTEND']),
      ], 429);
    }
    // The attempt counts before the check; a right code clears the count.
    $this->flood->register('vactory_otp.validate_account', $window, $uid);

    if ($this->codeMatches($user, $otp, $expiration)) {
      // A code is used once.
      $this->clearCode($user);
      $this->flood->clear('vactory_otp.validate_account', $uid);
      $request_time = $this->time->getRequestTime();
      return new JsonResponse([
        'uid' => (int) $user->id(),
        'timestamp' => $request_time,
        'hash' => CoreCompat::userPassRehash($user, $request_time),
      ]);
    }

    $this->flood->register('vactory_otp.validate_ip', 3600);
    return new JsonResponse([
      'message' => $this->t('OTP incorrect or expired'),
    ], 400);
  }

  /**
   * Whether the code is the unexpired code stored on the account.
   */
  protected function codeMatches(UserInterface $user, string $otp, int $expiration): bool {
    $stored = json_decode((string) $user->get('otp')->value, TRUE);
    $code = is_array($stored) ? $this->scalarString($stored['otp'] ?? NULL) : NULL;
    if ($code === NULL || $code === '' || !isset($stored['timestamp']) || !is_numeric($stored['timestamp'])) {
      return FALSE;
    }
    $age = $this->time->getRequestTime() - (int) $stored['timestamp'];
    return $age >= 0 && $age <= $expiration && hash_equals($code, $otp);
  }

  /**
   * Removes the code of the account, keeps its time for the cooldown.
   */
  protected function clearCode(UserInterface $user): void {
    $stored = json_decode((string) $user->get('otp')->value, TRUE);
    if (!is_array($stored) || !array_key_exists('otp', $stored)) {
      return;
    }
    $user->set('otp', json_encode(['timestamp' => $stored['timestamp'] ?? 0]));
    $user->save();
  }

  /**
   * A string, or an integer as a string; NULL for any other type.
   */
  protected function scalarString($value): ?string {
    if (is_int($value)) {
      return (string) $value;
    }
    return is_string($value) ? $value : NULL;
  }

}
