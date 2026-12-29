<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Routing\RouterInterface;

// phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
/**
 * Refused the front login of accounts with a role excluded from it.
 *
 * @deprecated in vactory_starter_kit:3.4.2 and is removed from
 *   vactory_starter_kit:4.0.0. The refusal is made by the login controller,
 *   DecoupledOauth2Token::excludedRoleRefusal(). The subscriber no longer
 *   listens to any event.
 * @see https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md
 */
// phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
class RequestSubscriberLimitiAuthAccess implements EventSubscriberInterface {

  /**
   * The router, without access checks.
   *
   * @var \Symfony\Component\Routing\RouterInterface
   */
  protected $router;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The password hashing service.
   *
   * @var \Drupal\Core\Password\PasswordInterface
   */
  protected $password;

  /**
   * Constructs a new RequestSubscriberLimitiAuthAccess object.
   */
  public function __construct(RouterInterface $router, EntityTypeManagerInterface $entity_type_manager, ConfigFactoryInterface $configFactory, PasswordInterface $password) {
    $this->entityTypeManager = $entity_type_manager;
    $this->router = $router;
    $this->configFactory = $configFactory;
    $this->password = $password;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() {
    // The refusal is made by the login controller, after the flood control.
    return [];
  }

  /**
   * Refuses the front login of an account with an excluded role.
   *
   * Only with the right password: with a wrong one, the account gets the
   * answer of any account (Redmine #71357).
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   */
  public function onRequest(RequestEvent $event) {
    // phpcs:ignore Drupal.Semantics.FunctionTriggerError.TriggerErrorSeeUrlFormat
    @trigger_error(__METHOD__ . '() is deprecated in vactory_starter_kit:3.4.2 and is removed from vactory_starter_kit:4.0.0. The login controller refuses the excluded roles. See https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md', E_USER_DEPRECATED);
    $request = $event->getRequest();
    try {
      $route_data = $this->router->matchRequest($request);
    }
    catch (\Exception $e) {
      return;
    }
    $username = $request->request->get('username');
    if ($route_data[RouteObjectInterface::ROUTE_NAME] !== 'vactory_decoupled.login_token' || empty($username)) {
      return;
    }
    $account_search = $this->entityTypeManager
      ->getStorage('user')
      ->loadByProperties(['name' => $username]);
    $account = reset($account_search);
    if (!$account) {
      return;
    }
    $roles_to_be_excluded = $this->configFactory->get('vactory_decoupled.settings')
      ->get('auth_roles_excluded') ?? [];
    $password = (string) $request->request->get('password');
    if (array_intersect($account->getRoles(), $roles_to_be_excluded) && $this->password->check($password, (string) $account->getPassword())) {
      $event->setResponse(new JsonResponse([
        'error' => 'auth_access_limit',
        'message' => 'Access denied',
      ], 403));
    }
  }

}
