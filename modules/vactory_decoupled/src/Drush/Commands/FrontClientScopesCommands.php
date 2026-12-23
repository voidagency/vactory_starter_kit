<?php

namespace Drupal\vactory_decoupled\Drush\Commands;

use Drupal\vactory_decoupled\OAuth2\FrontClientScopes;
use Drush\Commands\DrushCommands;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Gives the scopes of the editorial roles to the client of the front.
 *
 * Existing sites (Redmine #73254): an editor logged in through the front only
 * gets the permissions of their roles (drafts, reserved content) when the
 * client of the front has these roles as default scopes. A new site gets them
 * on the client created at install.
 */
final class FrontClientScopesCommands extends DrushCommands {

  /**
   * Constructs a FrontClientScopesCommands object.
   */
  public function __construct(
    private readonly FrontClientScopes $frontClientScopes,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('vactory_decoupled.front_client_scopes'),
    );
  }

  /**
   * Gives the scopes of roles to a client, as default scopes.
   *
   * Creates the missing role scopes, opens them to the user grants (password,
   * refresh_token...) and adds them to the default scopes of the client,
   * keeping the others. A token never gets more than its user has: the roles
   * of the scopes are intersected with those of the user. Running it again
   * changes nothing.
   *
   * @param string $client
   *   Entity id or client_id of the client of the front.
   * @param array $options
   *   The options.
   *
   * @command vactory-decoupled:front-client-scopes
   * @option roles Comma-separated role ids. Without it, the editorial roles
   *   shipped by the profile that exist (administrator, master,
   *   super_administrator, webmaster).
   * @usage drush vactory-decoupled:front-client-scopes my_front_client_id
   *   Gives the scopes of the editorial roles to the client.
   * @usage drush vactory-decoupled:front-client-scopes 2 --roles=webmaster,editor
   *   Gives the scopes of webmaster and editor to the client of id 2.
   */
  public function frontClientScopes(string $client, array $options = ['roles' => NULL]): void {
    $consumer = $this->frontClientScopes->loadClient($client);
    if (!$consumer) {
      throw new \InvalidArgumentException(sprintf('Unknown client: %s. Give its id or its client_id (/admin/config/services/consumer).', $client));
    }
    $roles = $options['roles'] ? array_values(array_filter(array_map('trim', explode(',', $options['roles'])))) : $this->frontClientScopes->editorialRoles();
    if (!$roles) {
      throw new \InvalidArgumentException('No role given, and none of the editorial roles of the profile exists: use --roles.');
    }
    $done = $this->frontClientScopes->apply($consumer, $roles);
    $label = sprintf('%s (%s)', $consumer->label(), $consumer->get('client_id')->value);
    $lines = [
      'created' => 'Scopes created: %s.',
      'opened' => 'Scopes opened to the user grants: %s.',
      'added' => 'Default scopes added to the client: %s.',
    ];
    foreach ($lines as $key => $line) {
      if ($done[$key]) {
        $this->output()->writeln(sprintf($line, implode(', ', $done[$key])));
      }
    }
    if (!array_filter($done)) {
      $this->output()->writeln(sprintf('Nothing to do: client %s already has the scopes of %s.', $label, implode(', ', $roles)));
      return;
    }
    $this->output()->writeln(sprintf('Client %s: done.', $label));
  }

}
