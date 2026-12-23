<?php

namespace Drupal\vactory_two_factors_auth\Form;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Routing\CurrentRouteMatch;
use Drupal\vactory_otp\Services\VactoryOtpService;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Second factor form: sends a code to the account, then checks it.
 *
 * @package Drupal\vactory_two_factors_auth\Form
 */
class TwoFactorsOTPForm extends FormBase {

  /**
   * Session key of the login waiting for its second factor.
   */
  const SESSION_KEY = 'vactory_two_factors_auth';

  /**
   * Time to enter the second factor after the password, in seconds.
   */
  const PENDING_LIFETIME = 900;

  /**
   * Code lifetime when the setting is empty, in seconds.
   */
  const DEFAULT_OTP_LIFETIME = 300;

  /**
   * Wrong codes allowed for one login, before the password is asked again.
   */
  const MAX_ATTEMPTS = 5;

  /**
   * Wrong codes allowed per account in the flood window.
   */
  const FLOOD_THRESHOLD = 10;

  /**
   * Flood window, in seconds.
   */
  const FLOOD_WINDOW = 3600;

  /**
   * Flood event name.
   */
  const FLOOD_EVENT = 'vactory_two_factors_auth.failed_otp';

  /**
   * The entityTypeManager service injection.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The current user object.
   *
   * @var \Drupal\user\Entity\User
   */
  protected $currentUserObject;

  /**
   * The session variables manager.
   *
   * @var \Drupal\Core\TempStore\PrivateTempStoreFactory
   */
  protected $privateTempStoreFactory;

  /**
   * Vactory OTP service injection.
   *
   * @var \Drupal\vactory_otp\Services\VactoryOtpService
   */
  protected $vactoryOTPManager;

  /**
   * Route match service injection.
   *
   * @var \Drupal\Core\Routing\CurrentRouteMatch
   */
  protected $currentRouteMatch;

  /**
   * The time service.
   *
   * @var \Drupal\Component\Datetime\TimeInterface
   */
  protected $time;

  /**
   * The flood service.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  protected $flood;

  /**
   * {@inheritdoc}
   */
  public function __construct(EntityTypeManagerInterface $entityTypeManager, PrivateTempStoreFactory $privateTempStoreFactory, VactoryOtpService $vactoryOTPManager, CurrentRouteMatch $currentRouteMatch) {
    $this->entityTypeManager = $entityTypeManager;
    $this->privateTempStoreFactory = $privateTempStoreFactory;
    $this->vactoryOTPManager = $vactoryOTPManager;
    $this->currentRouteMatch = $currentRouteMatch;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    // Instantiates this form class.
    $form = new static(
    // Load the service required to construct this class.
      $container->get('entity_type.manager'),
      $container->get('tempstore.private'),
      $container->get('vactory_otp.send_otp'),
      $container->get('current_route_match')
    );
    $form->time = $container->get('datetime.time');
    $form->flood = $container->get('flood');
    $form->setMessenger($container->get('messenger'));
    return $form;
  }

  /**
   * Returns a unique string identifying the form.
   *
   * The returned ID should be a unique string that can be a valid PHP function
   * name, since it's used in hook implementation names such as
   * hook_form_FORM_ID_alter().
   *
   * @return string
   *   The unique string identifying the form.
   */
  public function getFormId() {
    return 'vactory_two_factors_auth';
  }

  /**
   * Form constructor.
   *
   * @param array $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $pending = $this->getPendingLogin();
    if ($pending) {
      if ($this->currentUser()->isAuthenticated()) {
        throw new NotFoundHttpException();
      }

      $this->currentUserObject = $this->entityTypeManager->getStorage('user')
        ->load($pending['uid']);
      if (!$this->currentUserObject || $this->currentUserObject->isBlocked()) {
        throw new NotFoundHttpException();
      }
      if (empty($form_state->get('current_step'))) {
        $form_state->set('current_step', 0);
      }

      $form['wrapper'] = [
        '#type' => 'container',
        '#prefix' => '<div id="vactory-two-factors-otp-wrapper">',
        '#suffix' => '</div>',
      ];

      switch ($form_state->get('current_step')) {
        case 0:
          $this->chooseOtpMethodStep($form, $form_state);
          break;

        case 1:
          $this->enterRecievedOtpCodeStep($form, $form_state);
          break;
      }

      return $form;
    }
    throw new NotFoundHttpException();
  }

  /**
   * The login waiting for its second factor, opened by the password step.
   *
   * It lives in the session of the browser that gave the password, and the
   * address must carry its random token.
   *
   * @return array|null
   *   The pending login (uid, token, created, and once sent: otp,
   *   otp_created, attempts), or NULL.
   */
  protected function getPendingLogin(): ?array {
    $pending = $this->getRequest()->getSession()->get(static::SESSION_KEY);
    $token = (string) $this->currentRouteMatch->getRawParameter('uid');
    if (!is_array($pending) || empty($pending['token']) || empty($pending['uid'])
      || !hash_equals((string) $pending['token'], $token)) {
      return NULL;
    }
    if ($this->time->getRequestTime() - (int) $pending['created'] > static::PENDING_LIFETIME) {
      $this->getRequest()->getSession()->remove(static::SESSION_KEY);
      return NULL;
    }
    return $pending;
  }

  /**
   * Saves the pending login.
   */
  protected function setPendingLogin(array $pending): void {
    $this->getRequest()->getSession()->set(static::SESSION_KEY, $pending);
  }

  /**
   * Ends the pending login: the password must be given again.
   */
  protected function dropPendingLogin(): void {
    $this->getRequest()->getSession()->remove(static::SESSION_KEY);
  }

  /**
   * Step 1 form builder.
   */
  private function chooseOtpMethodStep(array &$form, FormStateInterface $form_state) {
    $user_email = $this->currentUserObject->get('mail')->value;
    $user_phone = $this->currentUserObject->get('field_telephone')->value;
    $otp_method_options = [];
    $email_pieces = explode('@', $user_email);
    $email_username = substr_replace($email_pieces[0], str_repeat('•', strlen($email_pieces[0]) - 2), 2);
    $email_domaine = substr_replace($email_pieces[1], str_repeat('•', strlen($email_pieces[1]) - 4), 1, -3);
    $otp_method_options['email'] = $email_username . '@' . $email_domaine;
    if (isset($user_phone) && !empty($user_phone)) {
      $otp_method_options['phone'] = substr_replace($user_phone, str_repeat('•', strlen($user_phone) - 5), 3, -2);
    }
    $form['wrapper']['otp_method'] = [
      '#type' => 'radios',
      '#title' => $this->t("Pour vérifier votre identité, sélectionnez un contact auprès duquel vous pouvez recevoir un code de vérification"),
      '#options' => $otp_method_options,
      '#required' => TRUE,
    ];
    $form['wrapper']['next'] = [
      '#type' => 'submit',
      '#value' => $this->t('Envoyer le code'),
      '#submit' => ['::nextStep'],
      '#ajax' => [
        'callback' => [$this, 'nextStepCallback'],
        'wrapper' => 'vactory-two-factors-otp-wrapper',
        'method' => 'replace',
      ],
    ];
  }

  /**
   * Step 2 form builder.
   */
  private function enterRecievedOtpCodeStep(array &$form, FormStateInterface $form_state) {
    $form['wrapper']['otp_code'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Code de vérification'),
      '#required' => TRUE,
      '#size' => 6,
      '#maxlength' => 6,
      '#attributes' => [
        'autocomplete' => 'one-time-code',
        'inputmode' => 'numeric',
      ],
    ];
    $form['wrapper']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Terminer'),
    ];
  }

  /**
   * Next step submit button ajax callback.
   */
  public function nextStepCallback(array &$form, FormStateInterface $form_state) {
    return $form['wrapper'];
  }

  /**
   * Next step submit button submit function.
   */
  public function nextStep(array &$form, FormStateInterface $form_state) {
    $config = $this->config('vactory_two_factors_auth.settings');
    $otp_method = $form_state->getValue('otp_method');
    $result = NULL;
    $otp_method_label = '';
    $otp = (string) random_int(100000, 999999);
    if ($otp_method == 'email') {
      $mail_subject = !empty($config->get('mail_message_subject')) ? $config->get('mail_message_subject') : $this->t("Code de vérification d'identité");
      $mail_body = [];
      $mail_body['value'] = !empty($config->get('mail_message_body')) ? $config->get('mail_message_body') : '';
      $otp_method_label = $this->t('mail');
      $user_email = $this->currentUserObject->get('mail')->value;
      $result = $this->vactoryOTPManager->sendOtpByMail($mail_subject, $user_email, $mail_body, $otp);
    }
    if ($otp_method == 'phone') {
      $sms_message = !empty($config->get('sms_message_body')) ? $config->get('sms_message_body') : '';
      $otp_method_label = $this->t('SMS');
      $user_phone = $this->currentUserObject->get('field_telephone')->value;
      $result = $this->vactoryOTPManager->sendOtpBySms($user_phone, $sms_message, $otp);
    }
    $pending = $this->getPendingLogin();
    if ($result && $pending) {
      $pending['otp'] = $otp;
      $pending['otp_created'] = $this->time->getRequestTime();
      // A new code does not reset the wrong attempts of this login.
      $pending['attempts'] = $pending['attempts'] ?? 0;
      $this->setPendingLogin($pending);
      $message = $this->t("Le code de verification est envoyé, merci de vérifier votre boîte @otp_mmehtod_label et de saisir le code ci-dessous.", ['@otp_mmehtod_label' => $otp_method_label]);
      $this->messenger()->addMessage($message);
      $form_state->set('current_step', 1);
      $form_state->setRebuild();
    }
    else {
      $form_state->set('current_step', 0);
      $form_state->setRebuild();
      $message = $this->t("Une erreur est survenue lors de génération/envoie de code de confirmation, merci de réessayer.");
      $this->messenger()->addError($message);
    }
  }

  /**
   * {@inheritDoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    if ($form_state->get('current_step') !== 1) {
      return;
    }
    $pending = $this->getPendingLogin();
    $flood = $this->flood;
    $flood_id = 'uid:' . $this->currentUserObject->id();
    if (!$pending || empty($pending['otp'])) {
      $form_state->setErrorByName('otp_code', $this->t("Le code saisi n'est plus valide, merci de vous reconnecter."));
      return;
    }
    if (!$flood->isAllowed(static::FLOOD_EVENT, static::FLOOD_THRESHOLD, static::FLOOD_WINDOW, $flood_id)) {
      $this->dropPendingLogin();
      $form_state->setErrorByName('otp_code', $this->t('Trop de tentatives, merci de réessayer plus tard.'));
      return;
    }
    $config = $this->config('vactory_two_factors_auth.settings');
    $otp_lifetime = (int) $config->get('otp_lifetime') ?: static::DEFAULT_OTP_LIFETIME;
    if ($this->time->getRequestTime() - (int) $pending['otp_created'] > $otp_lifetime) {
      unset($pending['otp']);
      $this->setPendingLogin($pending);
      $link = Link::createFromRoute($this->t('Essayer avec un autre code'), 'vactory_two_factors_auth.otp_form', ['uid' => $pending['token']]);
      $form_state->setErrorByName('otp_code', $this->t("Le code saisi n'est plus valide, @link", ['@link' => $link->toString()]));
      return;
    }
    $submitted_otp = trim((string) $form_state->getValue('otp_code'));
    if (!hash_equals((string) $pending['otp'], $submitted_otp)) {
      $flood->register(static::FLOOD_EVENT, static::FLOOD_WINDOW, $flood_id);
      $pending['attempts'] = ($pending['attempts'] ?? 0) + 1;
      if ($pending['attempts'] >= static::MAX_ATTEMPTS) {
        // The login ends: the password must be given again.
        $this->dropPendingLogin();
      }
      else {
        $this->setPendingLogin($pending);
      }
      $form_state->setErrorByName('otp_code', $this->t('Le code saisi est incorrecte'));
    }
  }

  /**
   * Form submission handler.
   *
   * @param array $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->dropPendingLogin();
    $this->flood->clear(static::FLOOD_EVENT, 'uid:' . $this->currentUserObject->id());
    $message = $this->t("Félicitaion votre identité a bien été vérifiée.");
    $this->messenger()->addMessage($message);
    $form_state->setRedirect('vactory_espace_prive.cleaned_profile');
    user_login_finalize($this->currentUserObject);
  }

}
