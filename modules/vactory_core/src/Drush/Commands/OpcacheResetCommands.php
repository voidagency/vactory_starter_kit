<?php

namespace Drupal\vactory_core\Drush\Commands;

use Drupal\vactory_core\Services\OpcacheResetTokens;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Path that resets OPcache in the web server, for a deployment script.
 *
 * Drush runs in the CLI: resetting OPcache there leaves the PHP-FPM pool
 * that serves the site as it was. The command gives a path, valid once for
 * five minutes, that the deployment script requests from the web server
 * (Redmine #73647).
 */
final class OpcacheResetCommands extends DrushCommands {

  /**
   * Constructs an OpcacheResetCommands object.
   */
  public function __construct(
    private readonly OpcacheResetTokens $tokens,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_core.opcache_reset_tokens'),
    );
  }

  /**
   * Prints the path of a single-use OPcache reset, valid five minutes.
   *
   * Only the path is printed, on one line, without host: the --uri of Drush
   * is often not the address of the site. POST it to the site, from the
   * server itself; the answer is JSON: {"status":"ok"}, "absent" (OPcache is
   * off) or "refused" (opcache.restrict_api). A used, expired or wrong path
   * answers 403.
   *
   * @command vactory-core:opcache-reset-link
   * @usage curl -fsS -X POST "https://example.com$(drush vactory-core:opcache-reset-link)"
   *   Resets OPcache in the PHP-FPM pool that serves example.com.
   */
  public function opcacheResetLink(): void {
    $this->output()->writeln($this->tokens->path($this->tokens->generate()));
  }

}
