<?php

namespace Drupal\vactory_paragraph_clipboard\Controller;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Utility\Error;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Controller for paragraph clipboard operations.
 */
class ClipboardController extends ControllerBase {

  /**
   * The paragraphs field the paste appends to.
   */
  const FIELD = 'field_vactory_paragraphs';

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The time service.
   */
  protected TimeInterface $time;

  /**
   * Moderation information, NULL without content moderation.
   *
   * @var \Drupal\content_moderation\ModerationInformationInterface|null
   */
  protected $moderationInformation = NULL;

  /**
   * Transition validation, NULL without content moderation.
   *
   * @var \Drupal\content_moderation\StateTransitionValidationInterface|null
   */
  protected $transitionValidation = NULL;

  /**
   * Constructs a ClipboardController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager) {
    $this->entityTypeManager = $entity_type_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = new static(
      $container->get('entity_type.manager')
    );
    $instance->time = $container->get('datetime.time');
    // Content moderation is optional.
    if ($container->has('content_moderation.moderation_information')) {
      $instance->moderationInformation = $container->get('content_moderation.moderation_information');
      $instance->transitionValidation = $container->get('content_moderation.state_transition_validation');
    }
    return $instance;
  }

  /**
   * Handles the paste operation.
   *
   * The copied paragraph must be visible to the account, and the target node
   * editable by it. The paste is saved as a new revision of the latest
   * revision of the node, the one its edit form shows; under content
   * moderation, in the default state of the workflow, so that a published
   * version stays as it is (Redmine #71359).
   *
   * @param \Symfony\Component\HttpFoundation\Request $request
   *   The request object.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The Ajax response.
   */
  public function paste(Request $request) {
    $data = json_decode($request->getContent(), TRUE);
    if (!is_array($data) || empty($data['paragraph_id']) || empty($data['node_id']) || !is_scalar($data['paragraph_id']) || !is_scalar($data['node_id'])) {
      return $this->error('Invalid data provided', JsonResponse::HTTP_BAD_REQUEST);
    }

    $paragraph = $this->entityTypeManager->getStorage('paragraph')->load($data['paragraph_id']);
    if (!$paragraph) {
      return $this->error('Paragraph not found', JsonResponse::HTTP_NOT_FOUND);
    }
    $node = $this->latestRevision($data['node_id']);
    if (!$node) {
      return $this->error('Node not found', JsonResponse::HTTP_NOT_FOUND);
    }
    if (!$paragraph->access('view') || !$node->access('update')) {
      return $this->error('Access denied', JsonResponse::HTTP_FORBIDDEN);
    }
    if (!$node->hasField(self::FIELD)) {
      return $this->error('No paragraphs field on this content', JsonResponse::HTTP_BAD_REQUEST);
    }
    if (!$this->prepareRevision($node)) {
      return $this->error('Access denied', JsonResponse::HTTP_FORBIDDEN);
    }

    try {
      // The paragraph is saved with the node, in the same transaction: no
      // orphan paragraph if the node cannot be saved.
      $cloned_paragraph = $paragraph->createDuplicate();
      $this->keepNodeLanguages($cloned_paragraph, $node);
      $node->get(self::FIELD)->appendItem($cloned_paragraph);
      $node->save();
    }
    catch (\Exception $e) {
      Error::logException($this->getLogger('vactory_paragraph_clipboard'), $e);
      return $this->error('The paragraph could not be pasted', JsonResponse::HTTP_INTERNAL_SERVER_ERROR);
    }

    return new JsonResponse([
      'status' => 'success',
      'message' => 'Paragraph successfully cloned',
      'paragraph_id' => $cloned_paragraph->id(),
    ], JsonResponse::HTTP_OK);
  }

  /**
   * The latest revision of a node, NULL if there is no such node.
   */
  protected function latestRevision(int|string $nid): ?NodeInterface {
    /** @var \Drupal\Core\Entity\RevisionableStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    $revision_id = $storage->getLatestRevisionId($nid);
    $node = $revision_id ? $storage->loadRevision($revision_id) : NULL;
    return $node instanceof NodeInterface ? $node : NULL;
  }

  /**
   * Makes the save a new revision; under moderation, in the default state.
   *
   * @return bool
   *   FALSE if the workflow does not let the account move the node to that
   *   state.
   */
  protected function prepareRevision(NodeInterface $node): bool {
    $node->setNewRevision(TRUE);
    $node->setRevisionUserId($this->currentUser()->id());
    $node->setRevisionCreationTime($this->time->getRequestTime());
    $node->setRevisionLogMessage('Paragraph pasted from the clipboard.');
    $workflow = $this->moderationInformation?->getWorkflowForEntity($node);
    if (!$workflow) {
      return TRUE;
    }
    $type = $workflow->getTypePlugin();
    $from = $type->getState($node->get('moderation_state')->value ?: $type->getInitialState($node)->id());
    $to = $type->getState($type->getConfiguration()['default_moderation_state'] ?? 'draft');
    $node->set('moderation_state', $to->id());
    return $from->canTransitionTo($to->id()) && $this->transitionValidation
      ->isTransitionValid($workflow, $from, $to, $this->currentUser(), $node);
  }

  /**
   * Keeps only the languages of the node on a pasted paragraph.
   *
   * A duplicate carries every translation of its source. A translation in a
   * language that the node does not have would show, once the node is
   * translated into it, the text of the page the paragraph was copied from
   * (Redmine #73135). The paragraphs inside it (tabs, accordions) are
   * duplicated with it and follow the same rule.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $paragraph
   *   The duplicated paragraph, not saved yet.
   * @param \Drupal\node\NodeInterface $node
   *   The node that receives the paragraph.
   */
  protected function keepNodeLanguages(ContentEntityInterface $paragraph, NodeInterface $node): void {
    foreach (array_keys($paragraph->getTranslationLanguages(FALSE)) as $langcode) {
      if (!$node->hasTranslation($langcode)) {
        $paragraph->removeTranslation($langcode);
      }
    }
    foreach ($paragraph->getFields(FALSE) as $items) {
      if (!$items instanceof EntityReferenceFieldItemListInterface || $items->getSetting('target_type') !== $paragraph->getEntityTypeId()) {
        continue;
      }
      foreach ($items as $item) {
        if ($item->entity instanceof ContentEntityInterface) {
          $this->keepNodeLanguages($item->entity, $node);
        }
      }
    }
  }

  /**
   * An error response.
   */
  protected function error(string $message, int $status): JsonResponse {
    return new JsonResponse(['status' => 'error', 'message' => $message], $status);
  }

}
