<?php

declare(strict_types=1);

namespace Drupal\vactory_decoupled\Resource;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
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
 * message that names no account. A request without name nor mail is still
 * refused (422). Redmine #73384.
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
   * Constructs the resource.
   */
  public function __construct(LoggerInterface $logger, EventDispatcherInterface $event_dispatcher) {
    $this->logger = $logger;
    $this->eventDispatcher = $event_dispatcher;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new self(
      $container->get('logger.factory')->get('user'),
      $container->get('event_dispatcher')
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
      $this->logger->notice('A password reset has been requested for %name (%email).', [
        '%name' => $account->getAccountName(),
        '%email' => $account->getEmail(),
      ]);
      try {
        $this->eventDispatcher->dispatch(new PasswordResetEvent($account, $document), UserResourcesEvents::PASSWORD_RESET);
      }
      catch (UnprocessableEntityHttpException $e) {
        $this->logger->error('The password reset e-mail could not be sent to %name: @message', [
          '%name' => $account->getAccountName(),
          '@message' => $e->getMessage(),
        ]);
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
    if (!$name && !$mail) {
      throw new UnprocessableEntityHttpException('Missing name or mail');
    }
    $users = $this->entityTypeManager->getStorage('user')
      ->loadByProperties($name ? ['name' => $name] : ['mail' => $mail]);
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
