<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface;
use Drupal\jsonapi_user_resources\Events\RegistrationEvent;
use Drupal\jsonapi_user_resources\Events\UserResourcesEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Limits the fields a JSON:API registration may set on the new account.
 *
 * The registration resource builds the account from the request payload. Only
 * the name, the e-mail and the password are always accepted, plus the profile
 * fields allowed in the back office ("Registration" tab of the decoupled
 * settings, config vactory_decoupled.settings:registration_allowed_fields).
 * Roles and status stay accepted but are decided by the site (roles by
 * UserRegistrationRolesSubscriber, status by the registration resource).
 * Any other field sent is refused with a 403 response naming the fields, as
 * JSON:API does when a field may not be set. The account number and the UUID
 * are never accepted: the site assigns them.
 *
 * The payload is checked on the request, before the registration resource
 * builds the account, then again on the registration validate event, before
 * the account is saved.
 *
 * @see \Drupal\vactory_decoupled\EventSubscriber\UserRegistrationRolesSubscriber
 * @see \Drupal\jsonapi_user_resources\Resource\Registration
 * @see \Drupal\vactory_decoupled\Form\DecoupledSettingsForm
 */
class UserRegistrationFieldsSubscriber implements EventSubscriberInterface {

  /**
   * Fields always accepted from the registration payload.
   */
  const ALWAYS_ACCEPTED = ['name', 'mail', 'pass'];

  /**
   * Fields accepted but whose value is decided by the site.
   */
  const SERVER_DECIDED = ['roles', 'status'];

  /**
   * Base fields that the back office may allow, besides configurable fields.
   */
  const ALLOWABLE_BASE_FIELDS = ['timezone', 'preferred_langcode'];

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Route of the JSON:API registration resource.
   */
  const ROUTE = 'jsonapi_user_resources.registration';

  /**
   * The entity field manager.
   *
   * @var \Drupal\Core\Entity\EntityFieldManagerInterface
   */
  protected $entityFieldManager;

  /**
   * The JSON:API resource type repository.
   *
   * @var \Drupal\jsonapi\ResourceType\ResourceTypeRepositoryInterface
   */
  protected $resourceTypeRepository;

  /**
   * Constructs the subscriber.
   */
  public function __construct(ConfigFactoryInterface $config_factory, EntityFieldManagerInterface $entity_field_manager, ResourceTypeRepositoryInterface $resource_type_repository) {
    $this->configFactory = $config_factory;
    $this->entityFieldManager = $entity_field_manager;
    $this->resourceTypeRepository = $resource_type_repository;
  }

  /**
   * Refuses a registration request whose payload sets a field not accepted.
   *
   * Runs before the registration resource builds the account from the
   * payload, so a refused field never reaches the account.
   *
   * @param \Symfony\Component\HttpKernel\Event\RequestEvent $event
   *   The request event.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the payload sets a field that is not accepted, or the UUID.
   */
  public function onRequest(RequestEvent $event) {
    $request = $event->getRequest();
    if ($request->attributes->get('_route') !== self::ROUTE) {
      return;
    }
    $data = Json::decode((string) $request->getContent())['data'] ?? NULL;
    if (!is_array($data)) {
      return;
    }
    $public_names = array_merge(
      array_keys((array) ($data['attributes'] ?? [])),
      array_keys((array) ($data['relationships'] ?? []))
    );
    $refused = isset($data['id']) ? ['id'] : [];
    $resource_type = $this->resourceTypeRepository->get('user', 'user');
    $accepted = $this->acceptedFields();
    foreach ($public_names as $public_name) {
      $internal_name = $resource_type ? $resource_type->getInternalName($public_name) : $public_name;
      if (!in_array($internal_name, $accepted, TRUE)) {
        $refused[] = $public_name;
      }
    }
    $this->refuse($refused);
  }

  /**
   * Refuses the registration when the payload sets a field not accepted.
   *
   * @param \Drupal\jsonapi_user_resources\Events\RegistrationEvent $event
   *   The registration validate event, dispatched before the account is saved.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When the payload sets a field that is not accepted.
   */
  public function onRegistrationValidate(RegistrationEvent $event) {
    $resource_object = $event->getDocument()->getData()->getIterator()->current();
    if (!$resource_object) {
      return;
    }
    $resource_type = $resource_object->getResourceType();
    $accepted = $this->acceptedFields();
    $refused = [];
    foreach (array_keys($resource_object->getFields()) as $public_name) {
      if (!in_array($resource_type->getInternalName($public_name), $accepted, TRUE)) {
        $refused[] = $public_name;
      }
    }
    $this->refuse($refused);
  }

  /**
   * Refuses the registration when fields were refused.
   *
   * @param string[] $refused
   *   Public names of the refused fields.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException
   *   When at least one field is refused.
   */
  protected function refuse(array $refused): void {
    if ($refused) {
      throw new AccessDeniedHttpException(sprintf('The following fields cannot be set on registration: %s.', implode(', ', $refused)));
    }
  }

  /**
   * Returns the internal names of the fields accepted from the payload.
   *
   * @return string[]
   *   Always accepted fields, server-decided fields and the fields allowed
   *   in the back office that are still allowable.
   */
  public function acceptedFields(): array {
    $configured = $this->configFactory->get('vactory_decoupled.settings')->get('registration_allowed_fields') ?? [];
    $allowed = array_intersect($configured, array_keys($this->allowableFields()));
    return array_merge(self::ALWAYS_ACCEPTED, self::SERVER_DECIDED, array_values($allowed));
  }

  /**
   * Returns the user fields that the back office may allow at registration.
   *
   * @return array
   *   Field labels, keyed by field name: the configurable fields of the user
   *   entity and the base fields listed in ALLOWABLE_BASE_FIELDS.
   */
  public function allowableFields(): array {
    $fields = [];
    foreach ($this->entityFieldManager->getFieldDefinitions('user', 'user') as $field_name => $definition) {
      $is_base = $definition->getFieldStorageDefinition()->isBaseField();
      if (!$is_base || in_array($field_name, self::ALLOWABLE_BASE_FIELDS, TRUE)) {
        $fields[$field_name] = (string) $definition->getLabel();
      }
    }
    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    // On the request, after routing (32). On validate, before
    // UserRegistrationRolesSubscriber (1000) and any other subscriber: a
    // refused payload stops the registration first.
    return [
      KernelEvents::REQUEST => ['onRequest', 0],
      UserResourcesEvents::REGISTRATION_VALIDATE => [
        'onRegistrationValidate',
        1010,
      ],
    ];
  }

}
