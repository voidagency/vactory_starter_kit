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
    return $instance;
  }

  /**
   * Generate OTP.
   */
  public function generateOtp(Request $request, $value) {
    $login_field = $this->config->get('login_field');
    $phone_field = $this->config->get('phone_field');
    $email_field = $this->config->get('email_field');
    $canal = $this->config->get('canal');

    $this->logger->get('vactory_otp')->info("OTP requested for : {$value}");

    $query = \Drupal::entityTypeManager()->getStorage('user')->getQuery();
    $query->accessCheck(FALSE);
    $query->condition($login_field, trim($value));
    $ids = $query->execute();
    if (!is_array($ids) || count($ids) !== 1) {
      return new JsonResponse([
        'error_message' => 'Invalid user',
      ], 400);
    }
    $user_id = reset($ids);
    $user = User::load($user_id);
    if (!$user instanceof UserInterface) {
      return new JsonResponse([
        'error_message' => 'Invalid user',
      ], 400);
    }
    // Check cooldown.
    $old_otp = $user->get('otp')->value;
    if ($old_otp) {
      $old_otp = json_decode($old_otp, TRUE);
      $timestamp = $old_otp['timestamp'];
      $cooldown = \Drupal::config('vactory_otp.settings')->get('cooldown');
      if ($this->time->getRequestTime() - $timestamp < $cooldown) {
        return new JsonResponse([
          'error_message' => $this->t('You have to wait @seconds seconds before you can request another OTP.', ['@seconds' => $cooldown]),
        ], 400);
      }
    }
    $otp = '';
    if ($canal == 'phone') {
      $sms_phone = $user->get($phone_field)->value;
      $otp = \Drupal::service('vactory_otp.send_otp')->sendSmsOtp($sms_phone);
    }
    if ($canal == 'email') {
      $email = $user->get($email_field)->value;
      $otp = \Drupal::service('vactory_otp.send_otp')->sendMailOtp($email);
    }
    if (!$otp) {
      return new JsonResponse([
        'error_message' => 'Cannot send SMS',
      ], 400);
    }
    $user_otp = [
      'otp' => $otp,
      'timestamp' => time(),
    ];
    $user->set('otp', json_encode($user_otp));
    try {
      $user->save();
    }
    catch (\Exception $e) {
      return new JsonResponse([
        'error_message' => 'Error occurred',
      ], 400);
    }
    return new JsonResponse([
      'uid' => $user->id(),
    ]);

  }

  /**
   * Validate OTP.
   */
  public function validateOtp(Request $request) {
    $body = json_decode($request->getContent(), TRUE);
    $uid = is_array($body) ? $this->scalarString($body['uid'] ?? NULL) : NULL;
    $otp = is_array($body) ? $this->scalarString($body['otp'] ?? NULL) : NULL;
    // The uid and the code are strings (an integer is accepted).
    if ($uid === NULL || !ctype_digit($uid) || $otp === NULL || $otp === '') {
      return new JsonResponse([
        'message' => $this->t('error occurred'),
      ], 400);
    }

    // Load user.
    $user = User::load($uid);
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

    if ($this->codeMatches($user, $otp, $expiration)) {
      // A code is used once.
      $this->flood->clear('vactory_otp.validate_account', $uid);
      $this->clearCode($user);
      $request_time = $this->time->getRequestTime();
      return new JsonResponse([
        'timestamp' => $request_time,
        'hash' => CoreCompat::userPassRehash($user, $request_time),
      ]);
    }

    $this->flood->register('vactory_otp.validate_ip', 3600);
    $this->flood->register('vactory_otp.validate_account', $window, $uid);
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
