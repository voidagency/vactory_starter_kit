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
 *
 * A 200 answer also gives "release": the real path of the application root
 * of the code that answered (see applicationRoot()). After a deployment
 * switches the "current" link, PHP-FPM may still run the previous release
 * until its realpath cache expires; the deployment script compares this path
 * with the release it has just installed. A refusal gives no path.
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
    private readonly string $appRoot,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_core.opcache_reset_tokens'),
      $container->get('vactory_core.opcache_resetter'),
      $container->get('logger.factory'),
      $container->getParameter('app.root'),
    );
  }

  /**
   * Resets OPcache and says how it went, or refuses.
   */
  public function reset(Request $request): JsonResponse {
    if (!$this->tokens->consume((string) $request->headers->get(self::HEADER, ''))) {
      return $this->answer(['status' => 'denied'], 403);
    }
    $status = $this->opcache->reset();
    $this->loggerFactory->get('vactory_core')->notice('OPcache reset requested with a deployment token: @status.', ['@status' => $status]);
    return $this->answer(['status' => $status, 'release' => self::applicationRoot($this->appRoot)], 200);
  }

  /**
   * Real path of the application root that contains a Drupal root.
   *
   * The application root is the directory of the composer.json of the
   * project: the Drupal root itself when it holds composer.json, otherwise
   * its parent (Drupal in web/ or docroot/). With Capistrano, it is the
   * release directory itself, not the web docroot below it. Every link is
   * resolved by realpath(), the "current" link and any link above it (a
   * /home that is a link, for example): the value equals what readlink -f
   * gives for the release directory. Without composer.json in either, the
   * real path of the Drupal root.
   *
   * @param string $drupal_root
   *   The Drupal root (app.root), as PHP found it.
   *
   * @return string
   *   An absolute path, without link.
   */
  public static function applicationRoot(string $drupal_root): string {
    $root = realpath($drupal_root) ?: $drupal_root;
    if (!is_file($root . '/composer.json') && is_file(dirname($root) . '/composer.json')) {
      return dirname($root);
    }
    return $root;
  }

  /**
   * JSON answer that no cache keeps.
   *
   * @param array $body
   *   The body.
   * @param int $code
   *   The HTTP status code.
   */
  private function answer(array $body, int $code): JsonResponse {
    $response = new JsonResponse($body, $code);
    // Slashes as is: the release reads as the path it is.
    $response->setEncodingOptions(JsonResponse::DEFAULT_ENCODING_OPTIONS | JSON_UNESCAPED_SLASHES);
    $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
    return $response;
  }

}
