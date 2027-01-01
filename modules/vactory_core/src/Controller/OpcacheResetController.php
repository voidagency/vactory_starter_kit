<?php

namespace Drupal\vactory_core\Controller;

use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\vactory_core\Services\OpcacheResetter;
use Drupal\vactory_core\Services\OpcacheResetTokens;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Resets OPcache in the PHP of the web server (Redmine #73647).
 *
 * POST /vactory-core/opcache-reset, with a token of the Drush command
 * vactory-core:opcache-reset-token in the X-Vactory-Opcache-Token header.
 * Open at the routing level, also in maintenance mode: the token is checked
 * and used here. A refusal is a small JSON answer, without error page nor
 * log entry. The answer is never cached.
 */
class OpcacheResetController implements ContainerInjectionInterface {

  /**
   * Header that carries the token.
   */
  public const HEADER = 'X-Vactory-Opcache-Token';

  /**
   * Constructs an OpcacheResetController object.
   */
  public function __construct(
    private readonly OpcacheResetTokens $tokens,
    private readonly OpcacheResetter $opcache,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_core.opcache_reset_tokens'),
      $container->get('vactory_core.opcache_resetter'),
      $container->get('logger.factory'),
    );
  }

  /**
   * Resets OPcache and says how it went, or refuses.
   */
  public function reset(Request $request): JsonResponse {
    if (!$this->tokens->consume((string) $request->headers->get(self::HEADER, ''))) {
      return $this->answer('denied', 403);
    }
    $status = $this->opcache->reset();
    $this->loggerFactory->get('vactory_core')->notice('OPcache reset requested with a deployment token: @status.', ['@status' => $status]);
    return $this->answer($status, 200);
  }

  /**
   * JSON answer that no cache keeps.
   */
  private function answer(string $status, int $code): JsonResponse {
    $response = new JsonResponse(['status' => $status], $code);
    $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
    return $response;
  }

}
