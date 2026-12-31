<?php

namespace Drupal\vactory_decoupled\Plugin\Validation\Constraint;

use Drupal\Component\Serialization\Json;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Routing\AdminContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\vactory_decoupled\ReCaptcha\RequestMethod\SafeDrupal8Post;
use GuzzleHttp\ClientInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use ReCaptcha\ReCaptcha;

/**
 * Validates the Recaptcha constraint.
 */
class RecaptchaValidator extends ConstraintValidator implements ContainerInjectionInterface {

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountInterface
   */
  protected $currentUser;

  /**
   * The admin context.
   *
   * @var \Drupal\Core\Routing\AdminContext
   */
  protected $adminContext;

  /**
   * The HTTP client used to reach the verification service.
   *
   * @var \GuzzleHttp\ClientInterface
   */
  protected $httpClient;

  /**
   * Creates a new RecaptchaValidator instance.
   */
  public function __construct(AccountInterface $current_user, AdminContext $admin_context, ClientInterface $http_client) {
    $this->currentUser = $current_user;
    $this->adminContext = $admin_context;
    $this->httpClient = $http_client;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('current_user'),
      $container->get('router.admin_context'),
      $container->get('http_client')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate($items, Constraint $constraint) {
    $request = \Drupal::request();
    $method = strtoupper($request->getMethod());
    $is_admin = $this->currentUser->hasPermission('skip CAPTCHA');

    if (in_array($method, [
      'GET',
      'HEAD',
      'CONNECT',
      'TRACE',
      'OPTIONS',
    ], TRUE) || $is_admin || $this->adminContext->isAdminRoute()) {
      return;
    }
    $raw_data = $request->getContent();
    $data = Json::decode($raw_data);
    $value = $data['data']['attributes']['g-recaptcha-response'] ?? '';

    if (empty($value)) {
      $this->context->buildViolation($constraint->required)
        ->atPath('g_recaptcha_response')
        ->setCode('factory-7a99-4df7-8ce9-46e416a1e60b')
        ->addViolation();
    }
    else {
      if (!$this->isValid($value)) {
        $this->context->buildViolation($constraint->notValid)
          ->atPath('g-recaptcha-response')
          ->addViolation();
      }
    }
  }

  /**
   * Is valid?
   */
  private function isValid($value) {
    $config = \Drupal::config('recaptcha.settings');
    $recaptcha_secret_key = $config->get('secret_key');
    // Use httpClient() to circumvent all issues with the Google library.
    $recaptcha = new ReCaptcha($recaptcha_secret_key, new SafeDrupal8Post($this->httpClient));

    // Ensures the hostname matches. Required if "Domain Name Validation" is
    // disabled for credentials.
    if ($config->get('verify_hostname')) {
      $recaptcha->setExpectedHostname($_SERVER['SERVER_NAME']);
    }

    $resp = $recaptcha->verify(
      $value,
      \Drupal::request()->getClientIp()
    );

    return $resp->isSuccess();
  }

}
