<?php

declare(strict_types=1);

namespace Drupal\vactory_decoupled\Resource;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Flood\FloodInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel;
use Drupal\jsonapi\JsonApiResource\LinkCollection;
use Drupal\jsonapi\JsonApiResource\NullIncludedData;
use Drupal\jsonapi\JsonApiResource\OmittedData;
use Drupal\jsonapi\JsonApiResource\ResourceObject;
use Drupal\jsonapi\ResourceResponse;
use Drupal\jsonapi\ResourceType\ResourceType;
use Drupal\jsonapi\ResourceType\ResourceTypeAttribute;
use Drupal\jsonapi_resources\Resource\EntityResourceBase;
use Drupal\jsonapi_user_resources\Events\PasswordResetEvent;
use Drupal\jsonapi_user_resources\Events\UserResourcesEvents;
use Drupal\user\UserInterface;
use Drupal\vactory_decoupled\EventSubscriber\JsonApiUserFloodSubscriber;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;
use Symfony\Component\Routing\Route;

/**
 * Password reset resource of jsonapi_user_resources, same answer for all.
 *
 * Replaces \Drupal\jsonapi_user_resources\Resource\PasswordReset on the
 * jsonapi_user_resources.password_reset route. The account is looked up and
 * the reset e-mail sent (PASSWORD_RESET event) as before, but the response
 * is the same whether the account exists, is blocked or not: 202, with a
 * message that names no account. A request without name nor mail, or with a
 * name or mail that is not a non-empty string, is refused (422).
 *
 * An active account without a local password (created by an identity
 * provider or an import) gets the same answer, without mail: its reset link
 * would lead nowhere, password/update and /oauth/one-time-token refuse it.
 * A warning is logged on the vactory_decoupled channel, without the account.
 * Redmine #73573.
 *
 * The account found is also counted by its id, with core's password form
 * counter and limit (user.password_request_user, user.flood: user_limit per
 * user_window): spellings that load the same account (name and mail, or
 * variants equal under the database collation) share it. Over the limit,
 * the answer stays the same and no mail is sent. Redmine #73384.
 *
 * @see \Drupal\vactory_decoupled\Routing\UserResourcesRouteSubscriber
 */
final class UserPasswordReset extends EntityResourceBase implements ContainerInjectionInterface {

  /**
   * The logger of the user channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $logger;

  /**
   * The event dispatcher.
   *
   * @var \Symfony\Component\EventDispatcher\EventDispatcherInterface
   */
  private $eventDispatcher;

  /**
   * The flood service.
   *
   * @var \Drupal\Core\Flood\FloodInterface
   */
  private $flood;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  private $configFactory;

  /**
   * The logger of the vactory_decoupled channel.
   *
   * @var \Psr\Log\LoggerInterface
   */
  private $decoupledLogger;

  /**
   * Constructs the resource.
   */
  public function __construct(LoggerInterface $logger, EventDispatcherInterface $event_dispatcher, FloodInterface $flood, ConfigFactoryInterface $config_factory, LoggerInterface $decoupled_logger) {
    $this->logger = $logger;
    $this->eventDispatcher = $event_dispatcher;
    $this->flood = $flood;
    $this->configFactory = $config_factory;
    $this->decoupledLogger = $decoupled_logger;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new self(
      $container->get('logger.factory')->get('user'),
      $container->get('event_dispatcher'),
      $container->get('flood'),
      $container->get('config.factory'),
      $container->get('logger.factory')->get('vactory_decoupled')
    );
  }

  /**
   * Handles the resource request.
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request.
   * @param \Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel $document
   *   The document.
   *
   * @return \Drupal\jsonapi\ResourceResponse
   *   The response, 202.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When the document names no account.
   */
  public function process(Request $request, JsonApiDocumentTopLevel $document): ResourceResponse {
    $account = $this->loadAccount($document);
    if ($account instanceof UserInterface && $account->isActive()) {
      if ((string) $account->getPassword() === '') {
        // An account without local password (identity provider, import) logs
        // in another way: its reset link would lead nowhere, password/update
        // and /oauth/one-time-token refuse it. Same answer, no mail, a
        // warning without the account. Redmine #73573.
        $this->decoupledLogger->warning('Password reset requested for an account without local password, no mail sent.');
      }
      elseif ($this->accountAllowed($account)) {
        $this->sendMail($account, $document);
      }
    }
    return new ResourceResponse(new JsonApiDocumentTopLevel(
      new OmittedData([]),
      new NullIncludedData(),
      new LinkCollection([]),
      ['message' => new TranslatableMarkup('If an active account matches, a password reset e-mail has been sent.')]
    ), 202);
  }

  /**
   * Counts a reset for the account, with core's password form limit.
   *
   * @param \Drupal\user\UserInterface $account
   *   The account found.
   *
   * @return bool
   *   FALSE when the account reached the limit: no mail is sent.
   */
  private function accountAllowed(UserInterface $account): bool {
    $config = $this->configFactory->get('user.flood');
    $limit = (int) ($config->get('user_limit') ?? 5);
    $window = (int) ($config->get('user_window') ?? 21600);
    if (!$this->flood->isAllowed('user.password_request_user', $limit, $window, (string) $account->id())) {
      $this->decoupledLogger->warning('Too many password_reset requests (account limit: @limit per @window seconds), no mail sent.', [
        '@limit' => $limit,
        '@window' => $window,
      ]);
      return FALSE;
    }
    $this->flood->register('user.password_request_user', $window, (string) $account->id());
    return TRUE;
  }

  /**
   * Sends the reset mail through the PASSWORD_RESET event.
   *
   * A failure (mail transport, subscriber of a project) is logged; the answer
   * stays the same.
   *
   * @param \Drupal\user\UserInterface $account
   *   The active account.
   * @param \Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel $document
   *   The document.
   */
  private function sendMail(UserInterface $account, JsonApiDocumentTopLevel $document): void {
    $this->logger->notice('A password reset has been requested for %name (%email).', [
      '%name' => $account->getAccountName(),
      '%email' => $account->getEmail(),
    ]);
    try {
      $this->eventDispatcher->dispatch(new PasswordResetEvent($account, $document), UserResourcesEvents::PASSWORD_RESET);
    }
    catch (\Throwable $e) {
      $this->logger->error('The password reset e-mail could not be sent to %name: @message', [
        '%name' => $account->getAccountName(),
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Loads the account named by the document, by name first, then by mail.
   *
   * @param \Drupal\jsonapi\JsonApiResource\JsonApiDocumentTopLevel $document
   *   The document.
   *
   * @return \Drupal\user\UserInterface|null
   *   The account, NULL if none matches.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException
   *   When the document holds several resources or names no account.
   */
  private function loadAccount(JsonApiDocumentTopLevel $document): ?UserInterface {
    $data = $document->getData();
    if ($data->getCardinality() !== 1) {
      throw new UnprocessableEntityHttpException("The request document's primary data must not be an array.");
    }
    $resource_object = $data->getIterator()->current();
    assert($resource_object instanceof ResourceObject);
    $name = $resource_object->getField('name');
    $mail = $resource_object->getField('mail');
    JsonApiUserFloodSubscriber::assertAccountAttributes(array_filter(
      ['name' => $name, 'mail' => $mail],
      static fn($value) => $value !== NULL
    ));
    if ($name === NULL && $mail === NULL) {
      throw new UnprocessableEntityHttpException('Missing name or mail');
    }
    $users = $this->entityTypeManager->getStorage('user')
      ->loadByProperties($name !== NULL ? ['name' => $name] : ['mail' => $mail]);
    $account = reset($users);
    return $account instanceof UserInterface ? $account : NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getRouteResourceTypes(Route $route, string $route_name): array {
    $fields = [
      'name' => new ResourceTypeAttribute('name'),
      'mail' => new ResourceTypeAttribute('mail'),
    ];
    return [
      new ResourceType('user', 'password-reset', NULL, FALSE, FALSE, TRUE, FALSE, $fields),
    ];
  }

}
