<?php

namespace Drupal\vactory_forums\Controller;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Increments the views counter of a forum topic.
 */
class ViewsCountController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * The language manager.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The config factory.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Constructs a ViewsCountController object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Core\Language\LanguageManagerInterface $languageManager
   *   The language manager.
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\Core\Session\AccountProxyInterface $currentUser
   *   The current user.
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    LanguageManagerInterface $languageManager,
    ConfigFactoryInterface $configFactory,
    AccountProxyInterface $currentUser,
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->languageManager = $languageManager;
    $this->configFactory = $configFactory;
    $this->currentUser = $currentUser;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('language_manager'),
      $container->get('config.factory'),
      $container->get('current_user')
    );
  }

  /**
   * Adds one view to the counter of a forum topic.
   *
   * @param int $nid
   *   The node id.
   *
   * @return \Symfony\Component\HttpFoundation\JsonResponse
   *   The result; 404 when the node does not exist or has no forum counter.
   */
  public function index(int $nid) {
    if (empty($nid)) {
      return new JsonResponse([
        'resources' => $this->t('Empty PARAMS!'),
        'status' => 404,
      ]);
    }
    $node = $this->entityTypeManager->getStorage('node')->load($nid);
    // Unknown node, or a node without the forum counter: not found, nothing
    // saved.
    if (!$node instanceof NodeInterface || !$node->hasField('field_forum_views_count')) {
      return new JsonResponse([
        'resources' => $this->t('Node not found!'),
        'status' => 404,
      ], 404);
    }
    $value = $node->get('field_forum_views_count')->value ?? 0;
    try {
      $node->set('field_forum_views_count', (int) $value + 1)->save();
    }
    catch (\Exception $exception) {
      $this->getLogger('vactory_forums')->error($exception->getMessage());
    }
    return new JsonResponse([
      'resources' => $this->t('Count changed succesfully'),
      'status' => 200,
    ]);
  }

}
