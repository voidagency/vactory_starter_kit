<?php

namespace Drupal\vactory_espace_prive\Services;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\user\UserInterface;

/**
 * Espace prive manager.
 */
class EspacePriveManager {

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * Password generator service.
   *
   * @var \Drupal\Core\Password\PasswordGeneratorInterface
   */
  protected $passwordGenerator;

  /**
   * Constructs an EspacePriveManager object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\Core\Password\PasswordGeneratorInterface|null $passwordGenerator
   *   The password generator. Omitting it is deprecated in
   *   vactory_starter_kit:3.4.0, and it is required from
   *   vactory_starter_kit:3.5.0.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    TimeInterface $time,
    ?PasswordGeneratorInterface $passwordGenerator = NULL,
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->configFactory = $configFactory;
    $this->time = $time;
    if ($passwordGenerator === NULL) {
      // A project that extends this class, or defines the service with the
      // three arguments of before 3.4.0, keeps working until 3.5.0. The
      // profile version scheme does not follow drupal.org's: the sniff on the
      // message layout does not apply.
      // phpcs:ignore Drupal.Semantics.FunctionTriggerError
      @trigger_error('Calling ' . __METHOD__ . '() without the $passwordGenerator argument is deprecated in vactory_starter_kit:3.4.0 and is removed from vactory_starter_kit:3.5.0. Pass the password_generator service. See https://github.com/voidagency/vactory_starter_kit/pull/1077', E_USER_DEPRECATED);
      $passwordGenerator = \Drupal::service('password_generator');
    }
    $this->passwordGenerator = $passwordGenerator;
  }

  /**
   * Reset webmasters password.
   */
  public function resetWebmastersPasswords() {
    $users = $this->entityTypeManager->getStorage('user')
      ->loadByProperties([
        'roles' => 'webmaster',
      ]);
    $config = $this->configFactory->get('vactory_espace_prive.settings');
    $password_lifetime = $config->get('password_lifetime');
    if ($password_lifetime) {
      $now = $this->time->getRequestTime();
      foreach ($users as $user) {
        if ($user->hasField('field_reset_password_date')) {
          $lrp_timestamp = $this->getLastResetPasswordTimestamp($user);
          if ($lrp_timestamp === NULL) {
            $user->set('field_reset_password_date', $this->formatDatetimeStorageValue($now));
            $user->save();
            continue;
          }
          $diff_days = ($now - $lrp_timestamp) / (60 * 60 * 24);
          if ($diff_days >= (int) $password_lifetime) {
            // A random password, one per account: the webmaster sets a new
            // one with the password reset form.
            $user->setPassword($this->passwordGenerator->generate());
            $user->set('field_reset_password_date', $this->formatDatetimeStorageValue($now));
            $user->save();
          }
        }
      }
    }
  }

  /**
   * Unix timestamp from field_reset_password_date (datetime field, ISO UTC).
   */
  protected function getLastResetPasswordTimestamp(UserInterface $user): ?int {
    $raw = $user->get('field_reset_password_date')->value;
    if ($raw === NULL || $raw === '') {
      return NULL;
    }
    // Allow legacy values stored as a numeric string.
    if (ctype_digit((string) $raw)) {
      return (int) $raw;
    }
    $date = \DateTimeImmutable::createFromFormat(
      DateTimeItemInterface::DATETIME_STORAGE_FORMAT,
      $raw,
      new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE)
    );
    return $date instanceof \DateTimeImmutable ? $date->getTimestamp() : NULL;
  }

  /**
   * Formats a unix timestamp for datetime field storage (UTC).
   *
   * @param int $timestamp
   *   Unix timestamp.
   *
   * @return string
   *   Datetime storage string.
   */
  protected function formatDatetimeStorageValue(int $timestamp): string {
    return gmdate(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $timestamp);
  }

  /**
   * Validate black listed mail.
   */
  public function validateEmail($email) {
    $valid = TRUE;
    $config = $this->configFactory->get('vactory_espace_prive.settings');
    if (!empty($config->get('domain_black_list'))) {
      $valid_domains = explode(';', $config->get('domain_black_list'));
      $email_domain = explode('@', $email)[1];
      if (in_array($email_domain, $valid_domains)) {
        $valid = FALSE;
      }
    }
    return $valid;
  }

}
