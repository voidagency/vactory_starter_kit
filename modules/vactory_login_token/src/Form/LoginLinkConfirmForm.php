<?php

namespace Drupal\vactory_login_token\Form;

use Drupal\Core\Access\CsrfTokenGenerator;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_login_token\Controller\TokenGenerateController;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirmation page of a login link: only its button logs in.
 *
 * Opening the link shows this page and changes nothing, so that a mail client
 * that opens the links of a message does not use the link (Redmine #71850).
 * Same principle as the one-time login link of the user module (user.reset,
 * user.reset.form, user.reset.login).
 *
 * @internal
 */
class LoginLinkConfirmForm extends FormBase {

  /**
   * Session key that keeps the visitor's session, and so the form token.
   */
  public const SESSION_KEY = 'vactory_login_token.confirm';

  /**
   * Constructs the form.
   */
  public function __construct(
    protected TokenGenerateController $tokenGenerator,
    protected CsrfTokenGenerator $csrfToken,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_login_token.token_generator'),
      $container->get('csrf_token'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'vactory_login_token_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $id = '', string $token = '') {
    $form_state->set('login_link', ['id' => $id, 'token' => $token]);
    $form['#title'] = $this->t('Log in');
    $form['message'] = [
      '#markup' => '<p>' . $this->t('Click on this button to log in to the site.') . '</p><p>' . $this->t('This login can be used only once.') . '</p>',
    ];
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Log in'),
    ];
    // The form builder gives a form token to authenticated users only: the
    // visitor of a login link is anonymous. An anonymous session is kept only
    // if it holds data, and the token needs the session.
    $this->getRequest()->getSession()->set(static::SESSION_KEY, $id);
    $form['#token'] = 'vactory_login_token.confirm:' . $id;
    $form['form_token'] = [
      '#type' => 'token',
      '#default_value' => $this->csrfToken->get($form['#token']),
      '#parents' => ['form_token'],
    ];
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    ['id' => $id, 'token' => $token] = $form_state->get('login_link');
    $this->getRequest()->getSession()->remove(static::SESSION_KEY);
    $form_state->setResponse($this->tokenGenerator->logInWithLink($id, $token));
  }

}
