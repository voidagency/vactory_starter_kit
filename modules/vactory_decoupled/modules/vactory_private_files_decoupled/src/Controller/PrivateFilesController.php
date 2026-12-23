<?php

namespace Drupal\vactory_private_files_decoupled\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\vactory_private_files_decoupled\VactoryPrivateFilesServices;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Class private files controller.
 */
class PrivateFilesController extends ControllerBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Account proxy interface.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Vactory privates files services.
   *
   * @var \Drupal\vactory_private_files_decoupled\VactoryPrivateFilesServices
   */
  protected $vactoryPrivateFilesServices;

  /**
   * Constructs document controller.
   */
  public function __construct(AccountProxyInterface $accountProxy, EntityTypeManagerInterface $entityTypeManager, VactoryPrivateFilesServices $vactoryPrivateFilesServices) {
    $this->currentUser = $accountProxy->getAccount();
    $this->entityTypeManager = $entityTypeManager;
    $this->vactoryPrivateFilesServices = $vactoryPrivateFilesServices;
  }

  /**
   * Create function.
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('current_user'),
      $container->get('entity_type.manager'),
      $container->get('vactory_private_files_decoupled')
    );
  }

  /**
   * Get user documents.
   */
  public function getUserPrivateFiles(Request $request) {
    $files = $this->entityTypeManager->getStorage('file')
      ->loadByProperties(['uid' => $this->currentUser->id()]);
    $results = $files ? $this->vactoryPrivateFilesServices->generatePrivateFilesUrls($files) : [];

    return new JsonResponse([
      'files' => $results,
      'count' => count($results),
    ], Response::HTTP_OK);
  }

  /**
   * Get Private Files From Fids.
   *
   * Only the files of the current account: an anonymous visitor cannot be
   * tied to the files it uploaded, it gets an empty list.
   */
  public function generateUrlForPrivateFileFromFids(Request $request) {
    $fids = array_filter(
      array_map('trim', explode(',', (string) $request->query->get('files', ''))),
      'ctype_digit'
    );
    if ($fids === [] || $this->currentUser->isAnonymous()) {
      return new JsonResponse(['files' => []], Response::HTTP_OK);
    }

    $storage = $this->entityTypeManager->getStorage('file');
    $fids = $storage->getQuery()
      ->condition('uid', $this->currentUser->id())
      ->condition('fid', array_values($fids), 'IN')
      ->accessCheck(TRUE)
      ->execute();
    $files = $fids ? $storage->loadMultiple($fids) : [];
    $results = $files ? $this->vactoryPrivateFilesServices->generatePrivateFilesUrls($files) : [];

    return new JsonResponse([
      'files' => array_values($results),
    ], Response::HTTP_OK);
  }

}
