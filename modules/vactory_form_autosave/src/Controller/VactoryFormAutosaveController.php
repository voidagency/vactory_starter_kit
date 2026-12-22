<?php

namespace Drupal\vactory_form_autosave\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Returns responses for Vactory Form Autosave routes.
 */
class VactoryFormAutosaveController extends ControllerBase {

  /**
   * Largest draft accepted, in bytes.
   */
  const MAX_DATA_LENGTH = 131072;

  /**
   * Most drafts kept for one account.
   */
  const MAX_DRAFTS = 50;

  /**
   * Database connection service.
   *
   * @var \Drupal\Core\Database\Connection
   */
  protected $database;

  /**
   * Vactory form autosave manager.
   *
   * @var \Drupal\vactory_form_autosave\Services\VactoryFormAutosaveManager
   */
  protected $formAutosaveManager;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->database = $container->get('database');
    $instance->formAutosaveManager = $container->get('vactory_form_autosave.manager');
    return $instance;
  }

  /**
   * Update form draft endpoint.
   */
  public function updateFormDraft() {
    $request = \Drupal::request();
    $form_id = $request->request->get('formId');
    $data = $request->request->get('formData');
    $session_id = $this->sessionId();
    if (!is_string($form_id) || $session_id === NULL) {
      return new JsonResponse([]);
    }
    if (!is_string($data)) {
      return new JsonResponse(['error' => 'Bad type of data param, expected string type'], 400);
    }
    if (strlen($data) > self::MAX_DATA_LENGTH) {
      return new JsonResponse(['error' => 'Draft too large'], 413);
    }
    $current_user = $this->currentUser();
    if (!$this->formAutosaveManager->isConcerned($form_id, $current_user)) {
      return new JsonResponse(['error' => 'No autosave for this form'], 403);
    }
    if ($this->formAutosaveManager->getFormDraft($form_id, $current_user, $session_id) === FALSE
      && $this->formAutosaveManager->countDrafts($current_user) >= self::MAX_DRAFTS) {
      return new JsonResponse(['error' => 'Too many drafts'], 429);
    }
    $code = $this->formAutosaveManager->updateFormDraft($data, $form_id, $current_user, $session_id);
    $messages = [
      1 => 'Draft has been successfully created',
      2 => 'Draft has been successfully updated',
    ];
    return new JsonResponse(['message' => $messages[$code] ?? '']);
  }

  /**
   * Get form draft.
   */
  public function getFormDraft() {
    $form_id = \Drupal::request()->request->get('formId');
    $session_id = $this->sessionId();
    $current_user = $this->currentUser();
    if (!is_string($form_id) || $session_id === NULL || !$this->formAutosaveManager->isConcerned($form_id, $current_user)) {
      return new JsonResponse(FALSE);
    }
    return new JsonResponse($this->formAutosaveManager->getFormDraft($form_id, $current_user, $session_id));
  }

  /**
   * The session id of the request, NULL without session.
   */
  protected function sessionId(): ?string {
    $session = \Drupal::request()->getSession();
    if ($session && method_exists($session, 'getId') && !empty($session->getId())) {
      return $session->getId();
    }
    return NULL;
  }

}
