<?php

namespace Drupal\vactory_core\Drush\Commands;

use Drupal\vactory_core\Services\OpcacheResetTokens;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Token that resets OPcache in the web server, for a deployment script.
 *
 * Drush runs in the CLI: resetting OPcache there leaves the PHP-FPM pool
 * that serves the site as it was. The command gives a token, valid once for
 * two minutes, that the deployment script sends to the web server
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
   * Prints a single-use OPcache reset token, valid two minutes.
   *
   * Only the token is printed, on one line. Send it to the site, from the
   * server itself, in the X-Vactory-Opcache-Token header of a POST to
   * /vactory-core/opcache-reset. The answer is JSON: {"status":"ok"},
   * "absent" (OPcache is off) or "refused" (opcache.restrict_api); a used,
   * expired or wrong token answers 403 {"status":"denied"}. Check for "ok"
   * in the answer: a redirect, for example, also ends curl without error.
   * Passing the header on stdin (curl -H @-) keeps the token out of the
   * process list ($SITE: https://example.com):
   *
   *   set -o pipefail
   *   drush vactory-core:opcache-reset-token 2>/dev/null
   *     | sed 's/^/X-Vactory-Opcache-Token: /'
   *     | curl -fsS -X POST -H @- "$SITE/vactory-core/opcache-reset"
   *     | grep -q '"status":"ok"'
   *
   * @command vactory-core:opcache-reset-token
   * @usage drush vactory-core:opcache-reset-token
   *   Prints a token for the POST above.
   */
  public function opcacheResetToken(): void {
    $this->output()->writeln($this->tokens->generate());
  }

}
