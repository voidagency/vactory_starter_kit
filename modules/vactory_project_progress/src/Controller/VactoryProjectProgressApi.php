<?php

namespace Drupal\vactory_project_progress\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\user\UserInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Project progress of the current account.
 *
 * The routes require a logged-in account. They read and write the progress of
 * the current account; the uuid the front sends is accepted when it is the
 * uuid of this account. Another account may only be targeted with the
 * "administer users" permission (Redmine #73382).
 */
class VactoryProjectProgressApi extends ControllerBase {

  /**
   * Largest accepted progress data (JSON string), in bytes.
   *
   * The front stores one entry per completed step and per category, keyed by
   * the uuid of the taxonomy term: about 60 bytes each. 32 KB holds more than
   * 500 entries, far above the steps of a project; the field of each account
   * stays bounded.
   */
  public const MAX_DATA_BYTES = 32768;

  /**
   * Entity repository interface.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->entityRepository = $container->get('entity.repository');
    return $instance;
  }

  /**
   * Saves the project progress of the current account.
   */
  public function postResult(Request $request) {
    // The data is a JSON string inside the JSON body: escaping may double it.
    $max_body = 2 * self::MAX_DATA_BYTES + 1024;
    if ((int) $request->headers->get('Content-Length') > $max_body || strlen((string) $request->getContent()) > $max_body) {
      return new JsonResponse(['message' => 'Data too large'], 413);
    }
    $req = json_decode($request->getContent());
    if (!is_object($req) || empty((array) $req)) {
      return new JsonResponse([
        'resources' => $this->t('Empty params!'),
        'req' => $req,
      ], 400);
    }
    if (isset($req->uuid) && !is_string($req->uuid)) {
      return new JsonResponse([
        'resources' => $this->t('Invalid user uuid!'),
      ], 400);
    }
    $user = $this->targetAccount($req->uuid ?? NULL);
    if ($user instanceof JsonResponse) {
      return $user;
    }
    if (!$user->hasField('field_project_progress')) {
      return new JsonResponse([
        'message' => "Project field doesn't exist",
      ], 400);
    }
    if (!isset($req->data)) {
      return new JsonResponse([
        'resources' => $this->t('Data is required!'),
      ], 400);
    }
    if (is_string($req->data) && strlen($req->data) > self::MAX_DATA_BYTES) {
      return new JsonResponse(['message' => 'Data too large'], 413);
    }
    // The front sends the progress as a JSON string.
    if (!is_string($req->data) || empty(json_decode($req->data, TRUE))) {
      return new JsonResponse([
        'message' => 'Invalid data',
      ], 400);
    }
    $user->set('field_project_progress', $req->data);
    $user->save();
    return new JsonResponse([
      'message' => 'Data saved successfully',
    ], 200);
  }

  /**
   * Returns the project progress of the current account.
   */
  public function getProject(Request $request) {
    $uuid = $request->query->get('uuid');
    $user = $this->targetAccount(is_string($uuid) ? $uuid : NULL);
    if ($user instanceof JsonResponse) {
      return $user;
    }
    if (!$user->hasField('field_project_progress')) {
      return new JsonResponse([
        'message' => "Project field doesn't exist",
      ], 400);
    }
    return new JsonResponse([
      'projectData' => $user->get('field_project_progress')->value,
    ], 200);
  }

  /**
   * Account whose progress is read or written.
   *
   * @param string|null $uuid
   *   The uuid sent by the front, if any.
   *
   * @return \Drupal\user\UserInterface|\Symfony\Component\HttpFoundation\JsonResponse
   *   The current account when no uuid or its own uuid is sent; another
   *   account only with "administer users"; else an error response.
   */
  protected function targetAccount(?string $uuid): UserInterface|JsonResponse {
    $current = $this->entityTypeManager()->getStorage('user')->load($this->currentUser()->id());
    if (!$current instanceof UserInterface || $current->isAnonymous()) {
      return new JsonResponse(['message' => 'Access denied'], 403);
    }
    if ($uuid === NULL || $uuid === '' || $uuid === $current->uuid()) {
      return $current;
    }
    // No lookup of another account without the permission: the answer does
    // not tell whether the uuid exists.
    if (!$this->currentUser()->hasPermission('administer users')) {
      return new JsonResponse(['message' => 'Access denied'], 403);
    }
    $user = $this->entityRepository->loadEntityByUuid('user', $uuid);
    if (!$user instanceof UserInterface) {
      return new JsonResponse([
        'resources' => $this->t('Invalid user uuid!'),
      ], 400);
    }
    return $user;
  }

}
