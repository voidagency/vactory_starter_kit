<?php

namespace Drupal\vactory_core\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\vactory_core\Services\OpcacheResetter;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Resets OPcache in the PHP of the web server (Redmine #73647).
 *
 * Reached only with a pending token (OpcacheResetAccessCheck), also in
 * maintenance mode. The answer is never cached.
 */
class OpcacheResetController implements ContainerInjectionInterface {

  /**
   * Constructs an OpcacheResetController object.
   */
  public function __construct(
    private readonly OpcacheResetter $opcache,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_core.opcache_resetter'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Resets OPcache and says how it went.
   */
  public function reset(): JsonResponse {
    $status = $this->opcache->reset();
    $this->loggerFactory->get('vactory_core')->notice('OPcache reset requested with a deployment token: @status.', ['@status' => $status]);
    $response = new JsonResponse(['status' => $status]);
    $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
    return $response;
  }

}
