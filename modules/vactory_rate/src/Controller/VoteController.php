<?php

namespace Drupal\vactory_rate\Controller;

use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\vactory_rate\RateVote;
use Drupal\votingapi\VoteResultFunctionManager;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Returns responses for Rate routes.
 */
class VoteController extends ControllerBase implements ContainerInjectionInterface {

  /**
   * The config factory wrapper to fetch settings.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $config;

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The cache tags invalidator.
   *
   * @var \Drupal\Core\Cache\CacheTagsInvalidatorInterface
   */
  protected $cacheTagsInvalidator;

  /**
   * The renderer service.
   *
   * @var \Drupal\Core\Render\RendererInterface
   */
  protected $renderer;

  /**
   * The vote service.
   *
   * @var \Drupal\vactory_rate\RateVote
   */
  protected $rateVote;

  /**
   * Votingapi result manager.
   *
   * @var \Drupal\votingapi\VoteResultFunctionManager
   */
  protected $resultManager;

  /**
   * Constructs a Vote Controller.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The config factory.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Cache\CacheTagsInvalidatorInterface $cache_tags_invalidator
   *   The cache tags invalidator.
   * @param \Drupal\Core\Render\RendererInterface $renderer
   *   The renderer service.
   * @param \Drupal\vactory_rate\RateVote $rate_vote
   *   The vote service.
   * @param \Drupal\votingapi\VoteResultFunctionManager $resultManager
   *   The vote result manager.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    EntityTypeManagerInterface $entity_type_manager,
    CacheTagsInvalidatorInterface $cache_tags_invalidator,
    RendererInterface $renderer,
    RateVote $rate_vote,
    VoteResultFunctionManager $resultManager,
  ) {
    $this->config = $config_factory->get('rate.settings');
    $this->entityTypeManager = $entity_type_manager;
    $this->cacheTagsInvalidator = $cache_tags_invalidator;
    $this->renderer = $renderer;
    $this->rateVote = $rate_vote;
    $this->resultManager = $resultManager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('entity_type.manager'),
      $container->get('cache_tags.invalidator'),
      $container->get('renderer'),
      $container->get('vactory_rate.vote'),
      $container->get('plugin.manager.votingapi.resultfunction')
    );
  }

  /**
   * Invalidate cache tags to update vote display.
   *
   * @param string $entity_type_id
   *   The entity type.
   * @param int $entity_id
   *   The entity id.
   * @param string $bundle
   *   The bundle name.
   */
  protected function invalidateCacheTags($entity_type_id, $entity_id, $bundle) {
    $invalidate_tags = [
      $entity_type_id . ':' . $entity_id,
      'vote:' . $bundle . ':' . $entity_id,
    ];
    $this->cacheTagsInvalidator->invalidateTags($invalidate_tags);
  }

  /**
   * Access to the vote, undo and results routes.
   *
   * The voted entity must exist and be visible to the account: a vote or its
   * results are refused on an entity the account cannot see.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param string $entity_type_id
   *   Entity type ID such as node.
   * @param int|string $entity_id
   *   Entity id of the entity type.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed if the account can view the entity.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the entity type or the entity does not exist.
   */
  public function access(AccountInterface $account, $entity_type_id, $entity_id): AccessResultInterface {
    return $this->loadVotedEntity($entity_type_id, $entity_id)->access('view', $account, TRUE);
  }

  /**
   * Loads the voted entity.
   *
   * @param string $entity_type_id
   *   Entity type ID such as node.
   * @param int|string $entity_id
   *   Entity id of the entity type.
   *
   * @return \Drupal\Core\Entity\EntityInterface
   *   The entity.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the entity type or the entity does not exist.
   */
  protected function loadVotedEntity($entity_type_id, $entity_id): EntityInterface {
    if (!$this->entityTypeManager->hasDefinition($entity_type_id)) {
      throw new NotFoundHttpException();
    }
    $entity = $this->entityTypeManager->getStorage($entity_type_id)->load($entity_id);
    if (!$entity) {
      throw new NotFoundHttpException();
    }
    return $entity;
  }

  /**
   * Whether a value is allowed for a vote type.
   *
   * Five stars: whole or half star from 0.5 to 5, as sent by the star widgets
   * of the fronts. Up/down: 1 or -1. No other vote type is accepted.
   *
   * @param string $vote_type_id
   *   Vote type id.
   * @param mixed $value
   *   The vote value, from the path.
   *
   * @return bool
   *   TRUE if the value is allowed.
   */
  protected function isAllowedValue($vote_type_id, $value): bool {
    if (!is_numeric($value)) {
      return FALSE;
    }
    $value = (float) $value;
    return match ($vote_type_id) {
      'fivestar' => $value >= 0.5 && $value <= 5 && fmod($value * 2, 1) == 0,
      'updown' => in_array($value, [1.0, -1.0], TRUE),
      default => FALSE,
    };
  }

  /**
   * Record a vote.
   *
   * @param string $entity_type_id
   *   Entity type ID such as node.
   * @param int $entity_id
   *   Entity id of the entity type.
   * @param string $vote_type_id
   *   Vote type id.
   * @param int|float|string $value
   *   The vote.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the entity, its type or the vote type does not exist.
   * @throws \Symfony\Component\HttpKernel\Exception\BadRequestHttpException
   *   If the value is not allowed for the vote type.
   */
  public function vote($entity_type_id, $entity_id, $vote_type_id, $value) {
    // Every check runs before the vote is stored.
    $entity = $this->loadVotedEntity($entity_type_id, $entity_id);
    if (!$this->entityTypeManager->getStorage('vote_type')->load($vote_type_id)) {
      throw new NotFoundHttpException();
    }
    if (!$this->isAllowedValue($vote_type_id, $value)) {
      throw new BadRequestHttpException('Vote value not allowed for this vote type.');
    }
    $voteStatus = $this->rateVote->vote($entity_type_id, $entity_id, $vote_type_id, $value, FALSE);
    $this->invalidateCacheTags($entity_type_id, $entity_id, $entity->bundle());
    $voteResults = $this->resultManager->getResults($entity_type_id, $entity_id);
    $obj_merged = (object) array_merge((array) $voteStatus, (array) $voteResults);
    return new JsonResponse($obj_merged);
  }

  /**
   * Undo a vote.
   *
   * @param string $entity_type_id
   *   Entity type ID such as node.
   * @param int $entity_id
   *   Entity id of the entity type.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response object.
   *
   * @throws \Symfony\Component\HttpKernel\Exception\NotFoundHttpException
   *   If the entity or its type does not exist.
   */
  public function undoVote($entity_type_id, $entity_id) {
    $entity = $this->loadVotedEntity($entity_type_id, $entity_id);
    $voteStat = $this->rateVote->undoVote($entity_type_id, $entity_id, FALSE);
    $this->invalidateCacheTags($entity_type_id, $entity_id, $entity->bundle());
    $voteRes = $this->resultManager->getResults($entity_type_id, $entity_id);
    $obj_merged = (object) array_merge((array) $voteStat, (array) $voteRes);
    return new JsonResponse($obj_merged);
  }

  /**
   * Display voting results.
   *
   * @param string $entity_type_id
   *   Entity type ID such as node.
   * @param int $entity_id
   *   Entity id of the entity type.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The response object.
   */
  public function results($entity_type_id, $entity_id) {
    $result = $this->resultManager->getResults($entity_type_id, $entity_id);
    $current_user = $this->currentUser()->id();
    $vote_storage = $this->entityTypeManager->getStorage('vote');
    $vote_ids = $vote_storage->getUserVotes(
      $current_user,
      'fivestar',
      $entity_type_id,
      $entity_id
    );
    $vote = 0;
    foreach ($vote_ids as $vote_id) {
      $user_vote = $vote_storage->load($vote_id);
      if ($user_vote->getVotedEntityId() === $entity_id) {
        $vote = $user_vote->getValue();
      }
    }
    $hasVoted = !empty($vote_ids);
    if (empty($result)) {
      return new JsonResponse([
        'status' => FALSE,
        'message' => 'No votes found',
        'user' => $current_user,
        'hasVoted' => $hasVoted,
      ]);
    }
    $obj = (object) array_merge(['status' => TRUE], (array) $result, [
      'user' => $current_user,
      'hasVoted' => $hasVoted,
      'vote' => $vote,
    ]);
    return new JsonResponse($obj);
  }

}
