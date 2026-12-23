<?php

namespace Drupal\vactory_login_token\Controller;

use Drupal\Component\Utility\Crypt;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_login_token\Form\LoginLinkConfirmForm;
use Symfony\Component\HttpFoundation\RedirectResponse;

/**
 * Class TokenGenerateController.
 *
 * A login link works once, for 24 hours at most, and only a hash of its token
 * is stored on the account. Opening it shows a confirmation page, whose
 * button logs in (Redmine #71850).
 *
 * @package Drupal\vactory_login_token\Controller
 */
class TokenGenerateController extends ControllerBase {

  /**
   * Longest lifetime of a login link, in seconds.
   */
  public const MAX_LIFETIME = 86400;

  /**
   * Flood event of the failed openings of a link, per IP address.
   */
  public const FLOOD_IP_EVENT = 'vactory_login_token.failed_login_ip';

  /**
   * Flood event of the failed openings of a link, per account.
   */
  public const FLOOD_USER_EVENT = 'vactory_login_token.failed_login_user';

  /**
   * Generates a login link for the account and shows it once.
   */
  public function content($user) {
    return $this->linkPage($user, 'generate');
  }

  /**
   * Replaces the login link of the account and shows it once.
   */
  public function regenerer($user) {
    return $this->linkPage($user, 'regeneated');
  }

  /**
   * Page showing a new login link of the account.
   */
  protected function linkPage($user, string $from): array {
    $token = $this->generateToken($user, $from);
    if ($token === NULL) {
      return ['#markup' => $this->t('Login links are not available for this account.')];
    }
    $reginererUrl = Url::fromRoute('vactory_login_token.regenerate_token', ['user' => $user])->toString();
    $tokenUrl = Url::fromRoute('vactory_login_token.login_with_token', ['id' => $user, 'token' => $token])->toString();
    return [
      '#theme' => 'token_details',
      '#content' => [
        'token' => $token,
        'url' => $reginererUrl,
        'token_url' => $tokenUrl,
      ],
      '#cache' => ['max-age' => 0],
    ];
  }

  /**
   * Generates a login link for the account; its previous link stops working.
   *
   * @return string|null
   *   The token of the link, or NULL when the account cannot have one (unknown
   *   account, or administration account).
   */
  public function generateToken($userId, $from) {
    $entity = User::load($userId);
    if (!$entity instanceof UserInterface || $entity->isAnonymous() || static::isAdministrationAccount($entity)) {
      $this->messenger()->addMessage($this->t('Login links are not available for this account.'), MessengerInterface::TYPE_WARNING);
      return NULL;
    }
    $token = Crypt::randomBytesBase64(64);
    $entity->set('field_token', static::hashToken($token));
    $entity->set('field_token_experation_date', \Drupal::time()->getCurrentTime() + $this->lifetime());
    $entity->save();
    if ($from == 'regeneated') {
      $this->messenger()->addMessage($this->t('Your token has been regenrated.'), MessengerInterface::TYPE_STATUS);
    }
    elseif ($from == 'generate') {
      $this->messenger()->addMessage($this->t('Your token has been generated.'), MessengerInterface::TYPE_STATUS);
    }
    return $token;
  }

  /**
   * Lifetime of a new link: the configured one, 24 hours at most.
   */
  protected function lifetime(): int {
    $configured = (int) $this->config('vactory_login_token.settings')->get('expiration_time');
    return $configured > 0 ? min($configured, static::MAX_LIFETIME) : static::MAX_LIFETIME;
  }

  /**
   * Hash of a token, as stored on the account.
   */
  public static function hashToken(string $token): string {
    return Crypt::hashBase64($token);
  }

  /**
   * Whether the account administers accounts or login links.
   *
   * Such an account never logs in by a link. "administer users" is also held
   * by the administrator role and by user 1.
   */
  public static function isAdministrationAccount(AccountInterface $account): bool {
    return $account->hasPermission('administer users')
      || $account->hasPermission('Administrer Token Login');
  }

  /**
   * Page of a login link: a confirmation page whose button logs in.
   *
   * Opening the link logs nobody in and does not use it (Redmine #71850): a
   * mail client may open the links of a message before the person does.
   */
  public function login($id, $token) {
    $isAuthentifie = \Drupal::currentUser();
    if ($isAuthentifie->isAuthenticated()) {
      \Drupal::messenger()->addMessage(t('vous êtes déja connecter'), MessengerInterface::TYPE_WARNING);
      $profile_url = Url::fromRoute('vactory_login_token.authentication_profile');
      return new RedirectResponse($profile_url->toString());
    }
    \Drupal::service('page_cache_kill_switch')->trigger();
    $id = (string) $id;
    $token = (string) $token;
    $user_identifier = $this->floodIdentifier($id);
    $allowed = $this->floodAllowed($user_identifier);
    if (!$allowed || !$this->accountOfLink($id, $token)) {
      return $this->refuse($user_identifier, $allowed);
    }
    return $this->formBuilder()->getForm(LoginLinkConfirmForm::class, $id, $token);
  }

  /**
   * Logs the account of a link in and uses the link, if it is still valid.
   *
   * Called by the button of the confirmation page.
   */
  public function logInWithLink(string $id, string $token): RedirectResponse {
    $profile_url = Url::fromRoute('vactory_login_token.authentication_profile')->toString();
    $user_identifier = $this->floodIdentifier($id);
    $allowed = $this->floodAllowed($user_identifier);
    // One login at a time per account, so that a link works once.
    $lock = \Drupal::lock();
    $lock_name = 'vactory_login_token.login:' . mb_substr($id, 0, 32);
    $locked = $allowed && $lock->acquire($lock_name);
    $account = $locked ? $this->accountOfLink($id, $token) : NULL;
    if (!$account) {
      if ($locked) {
        $lock->release($lock_name);
      }
      return $this->refuse($user_identifier, $allowed);
    }

    \Drupal::flood()->clear(static::FLOOD_USER_EVENT, $user_identifier);
    // The link works once.
    $account->set('field_token', NULL);
    $account->set('field_token_experation_date', NULL);
    $account->save();
    $lock->release($lock_name);
    user_login_finalize($account);
    $destination = $this->config('vactory_login_token.settings')->get('destination');
    return new RedirectResponse(empty($destination) ? $profile_url : $destination);
  }

  /**
   * Flood identifier of the account of a link, as for the login form.
   */
  protected function floodIdentifier(string $id): string {
    $ip = (string) \Drupal::request()->getClientIp();
    return mb_substr($id, 0, 32) . ($this->config('user.flood')->get('uid_only') ? '' : '-' . $ip);
  }

  /**
   * Whether failed openings still allow this one (user.flood settings).
   */
  protected function floodAllowed(string $user_identifier): bool {
    $flood = \Drupal::flood();
    $flood_config = $this->config('user.flood');
    return $flood->isAllowed(static::FLOOD_IP_EVENT, (int) $flood_config->get('ip_limit'), (int) $flood_config->get('ip_window'))
      && $flood->isAllowed(static::FLOOD_USER_EVENT, (int) $flood_config->get('user_limit'), (int) $flood_config->get('user_window'), $user_identifier);
  }

  /**
   * Refuses a link: counts the failure and shows one message, whatever why.
   */
  protected function refuse(string $user_identifier, bool $allowed): RedirectResponse {
    if ($allowed) {
      $flood = \Drupal::flood();
      $flood_config = $this->config('user.flood');
      $flood->register(static::FLOOD_IP_EVENT, (int) $flood_config->get('ip_window'));
      $flood->register(static::FLOOD_USER_EVENT, (int) $flood_config->get('user_window'), $user_identifier);
    }
    $this->messenger()->addMessage($this->t('This login link is not valid or has expired.'), MessengerInterface::TYPE_WARNING);
    return new RedirectResponse(Url::fromRoute('vactory_login_token.authentication_profile')->toString());
  }

  /**
   * The account a link logs in, or NULL if the link is not valid.
   */
  protected function accountOfLink(string $id, string $token): ?UserInterface {
    // Read from the database: another opening may have just used the link.
    $account = ctype_digit($id) ? $this->entityTypeManager()->getStorage('user')->loadUnchanged($id) : NULL;
    if (!$account || $account->isAnonymous() || $account->isBlocked() || static::isAdministrationAccount($account)) {
      return NULL;
    }
    $stored = (string) $account->get('field_token')->value;
    $expires = (int) $account->get('field_token_experation_date')->value;
    if ($stored === '' || $token === '' || $expires <= \Drupal::time()->getCurrentTime()) {
      return NULL;
    }
    return hash_equals($stored, static::hashToken($token)) ? $account : NULL;
  }

  // phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat

  /**
   * Generates a login link for active accounts, administration ones excepted.
   *
   * @param int|string $selected
   *   Accounts: 0 without a link, 1 with a link, any other value all.
   *
   * @return string[]
   *   The token of each new link, by account id: links are shown nowhere else.
   *
   * @deprecated in vactory_starter_kit:3.4.2 and is removed from
   *   vactory_starter_kit:3.5.0. Call generateToken() for each account, and
   *   send the link built with the token it returns.
   *
   * @see https://github.com/voidagency/vactory_starter_kit/pull/1356
   */
  // phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
  public function generateTokenEnMasse($selected) {
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat
    @trigger_error(__METHOD__ . '() is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:3.5.0. Call generateToken() for each account and send the link built with the token it returns. See https://github.com/voidagency/vactory_starter_kit/pull/1356', E_USER_DEPRECATED);
    $entity = \Drupal::entityTypeManager()->getStorage('user');
    $ids = $entity->getQuery()
      ->condition('status', 1)
      ->accessCheck(FALSE);
    switch ($selected) {
      case 0: $ids = $ids->notExists('field_token');
        break;

      case 1: $ids = $ids->condition('field_token', NULL, 'is not');
        break;

    }
    $users = array_filter($entity->loadMultiple($ids->execute()), fn (UserInterface $user) => !static::isAdministrationAccount($user));
    $tokens = [];
    foreach ($users as $user) {
      $tokens[$user->id()] = $this->generateToken($user->id(), '');
    }
    if (empty($tokens)) {
      \Drupal::messenger()->addMessage(t('0 token generated'), MessengerInterface::TYPE_WARNING);
    }
    else {
      \Drupal::messenger()->addMessage('Your token has been generated for ' . count($tokens) . ' users.', MessengerInterface::TYPE_STATUS);
    }
    return $tokens;
  }

}
