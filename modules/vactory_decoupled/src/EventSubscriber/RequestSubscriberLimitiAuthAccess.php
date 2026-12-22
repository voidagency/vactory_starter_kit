<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Password\PasswordInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\RouterInterface;

/**
 * Refuses the front login of accounts with a role excluded from it.
 *
 * Setting auth_roles_excluded of vactory_decoupled.settings.
 */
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
    $events[KernelEvents::REQUEST] = ['onRequest'];

    return $events;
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
