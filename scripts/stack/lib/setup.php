<?php

/**
 * @file
 * Réglages d'une instance « stack », lancé par « drush php:script ».
 *
 * Usage : drush php:script /var/www/stack/tool/setup.php -- <étape>...
 * Étapes : mail, accounts, oauth.
 *
 * Lit les secrets dans /var/www/stack/secrets.env et ne les affiche jamais.
 * Idempotent : relancé à chaque « stack up ».
 */

use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Plugin\Oauth2GrantManager;
use Drupal\user\Entity\User;

$stack_steps = array_slice($extra ?? [], 0);
if (empty($stack_steps)) {
  $stack_steps = ['mail', 'accounts', 'oauth'];
}

/**
 * Lit secrets.env (clé=valeur).
 */
function stack_secrets(): array {
  $values = [];
  $file = '/var/www/stack/secrets.env';
  if (!is_readable($file)) {
    throw new \RuntimeException('secrets.env illisible dans le conteneur.');
  }
  foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
    if ($line[0] === '#' || !str_contains($line, '=')) {
      continue;
    }
    [$key, $value] = explode('=', $line, 2);
    $values[trim($key)] = $value;
  }
  return $values;
}

/**
 * Envoi des mails vers le Mailpit de ddev (SMTP localhost:1025, sans TLS).
 */
function stack_setup_mail(): void {
  $module_handler = \Drupal::moduleHandler();
  $done = [];
  if ($module_handler->moduleExists('symfony_mailer')) {
    $storage = \Drupal::entityTypeManager()->getStorage('mailer_transport');
    $transport = $storage->load('stack_mailpit');
    if (!$transport) {
      $transport = $storage->create([
        'id' => 'stack_mailpit',
        'label' => 'Mailpit (stack)',
        'plugin' => 'smtp',
      ]);
    }
    $transport->set('configuration', [
      'user' => '',
      'pass' => '',
      'host' => 'localhost',
      'port' => 1025,
      'query' => ['verify_peer' => FALSE, 'local_domain' => ''],
    ]);
    $transport->save();
    $transport->setAsDefault();
    $done[] = 'symfony_mailer : transport stack_mailpit par défaut';
  }
  if ($module_handler->moduleExists('smtp')) {
    \Drupal::configFactory()->getEditable('smtp.settings')
      ->set('smtp_on', TRUE)
      ->set('smtp_host', 'localhost')
      ->set('smtp_port', '1025')
      ->set('smtp_protocol', 'standard')
      ->set('smtp_username', '')
      ->set('smtp_password', '')
      ->save();
    $done[] = 'smtp : localhost:1025';
  }
  if (!$done) {
    // Sans module d'envoi : PHP mail() de ddev va déjà dans Mailpit.
    $done[] = 'mail() PHP de ddev (Mailpit)';
  }
  print 'mail: ' . implode(' ; ', $done) . PHP_EOL;
}

/**
 * Valeurs de secrets.env exigées par une étape.
 */
function stack_required_secrets(array $keys): array {
  $secrets = stack_secrets();
  foreach ($keys as $key) {
    if (empty($secrets[$key])) {
      throw new \RuntimeException("Valeur manquante dans secrets.env : $key");
    }
  }
  return $secrets;
}

/**
 * Comptes de test : stack_user (authentifié), stack_editor (administrateur).
 *
 * Sans lien avec OAuth : créés aussi avec --no-oauth (stack uli, e2e).
 */
function stack_setup_accounts(): void {
  $secrets = stack_required_secrets(['STACK_USER_PASSWORD', 'STACK_EDITOR_PASSWORD']);
  $accounts = [
    'stack_user' => [$secrets['STACK_USER_PASSWORD'], []],
    'stack_editor' => [$secrets['STACK_EDITOR_PASSWORD'], ['administrator']],
  ];
  foreach ($accounts as $name => [$password, $roles]) {
    $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => $name]);
    $user = $users ? reset($users) : User::create([
      'name' => $name,
      'mail' => $name . '@example.com',
    ]);
    $user->setPassword($password);
    $user->activate();
    foreach ($roles as $role) {
      $user->addRole($role);
    }
    $user->save();
  }
  print 'accounts: stack_user, stack_editor' . PHP_EOL;
}

/**
 * Scope du rôle administrateur, ouvert à tous les grants (simple_oauth 6).
 *
 * Équivalent du rôle « administrator » d'un client en simple_oauth 5 : donné
 * à tous les jetons du client, quel que soit le grant. Scope propre à
 * l'instance : les scopes du site ne changent pas.
 */
function stack_admin_scope(array $grant_types): string {
  $id = 'stack_administrator';
  $scope = Oauth2Scope::load($id) ?? Oauth2Scope::create(['id' => $id, 'name' => $id]);
  $scope->set('description', 'Administration (stack)');
  $scope->set('grant_types', array_fill_keys($grant_types, ['status' => TRUE]));
  $scope->set('granularity_id', Oauth2ScopeInterface::GRANULARITY_ROLE);
  $scope->set('granularity_configuration', [Oauth2ScopeInterface::GRANULARITY_ROLE => 'administrator']);
  $scope->save();
  return $scope->id();
}

/**
 * Privilèges d'un client : rôles (simple_oauth 5) ou scopes (simple_oauth 6).
 *
 * Avec simple_oauth 5, les rôles d'un client sont donnés à tous les jetons
 * qu'il émet. Avec simple_oauth 6, ce sont ses scopes par défaut ; le client
 * n'accepte que les grants de son champ grant_types : tous ceux du site,
 * comme un client de simple_oauth 5.
 */
function stack_client_privileges(Consumer $consumer, bool $admin): void {
  if ($consumer->hasField('roles')) {
    $consumer->set('roles', $admin ? [['target_id' => 'administrator']] : []);
    return;
  }
  $grant_types = array_keys(Oauth2GrantManager::getAvailablePluginsAsOptions());
  $consumer->set('grant_types', $grant_types);
  $consumer->set('scopes', $admin ? [['scope_id' => stack_admin_scope($grant_types)]] : []);
}

/**
 * Clés de signature et clients OAuth de test.
 */
function stack_setup_oauth(): void {
  $secrets = stack_required_secrets([
    'STACK_FRONT_CLIENT_ID',
    'STACK_FRONT_CLIENT_SECRET',
    'STACK_ADMIN_CLIENT_ID',
    'STACK_ADMIN_CLIENT_SECRET',
  ]);
  if (!\Drupal::moduleHandler()->moduleExists('simple_oauth')) {
    throw new \RuntimeException('simple_oauth absent : relancer avec --no-oauth.');
  }

  \Drupal::configFactory()->getEditable('simple_oauth.settings')
    ->set('public_key', '/var/www/stack/keys/public.key')
    ->set('private_key', '/var/www/stack/keys/private.key')
    ->save();

  // Le client du front n'a aucun privilège : ses jetons n'ont que ceux de
  // leur utilisateur.
  $clients = [
    [$secrets['STACK_FRONT_CLIENT_ID'], $secrets['STACK_FRONT_CLIENT_SECRET'], FALSE, 'Front (stack)'],
    [$secrets['STACK_ADMIN_CLIENT_ID'], $secrets['STACK_ADMIN_CLIENT_SECRET'], TRUE, 'Administration (stack)'],
  ];
  $editors = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['name' => 'stack_editor']);
  $editor = $editors ? reset($editors)->id() : NULL;
  $storage = \Drupal::entityTypeManager()->getStorage('consumer');
  foreach ($clients as [$client_id, $secret, $admin, $label]) {
    $found = $storage->loadByProperties(['client_id' => $client_id]);
    $consumer = $found ? reset($found) : Consumer::create([
      'client_id' => $client_id,
      'label' => $label,
    ]);
    $consumer->set('label', $label);
    $consumer->set('secret', $secret);
    $consumer->set('confidential', TRUE);
    stack_client_privileges($consumer, $admin);
    // Utilisateur des jetons « client_credentials » : stack_editor pour le
    // client administrateur, aucun pour le front (grant refusé).
    $consumer->set('user_id', $admin ? $editor : NULL);
    $consumer->save();
  }

  // Connexion locale sans captcha : la route de connexion du front est
  // retirée des routes protégées de l'instance.
  $config = \Drupal::configFactory()->getEditable('vactory_decoupled.settings');
  $routes = (string) $config->get('routes');
  if ($routes !== '') {
    $kept = array_filter(preg_split('/\R/', $routes), fn($route) => !str_contains($route, 'oauth/login-token'));
    $config->set('routes', implode("\n", $kept))->save();
  }
  print 'oauth: clés, 2 clients' . PHP_EOL;
}

foreach ($stack_steps as $stack_step) {
  match ($stack_step) {
    'mail' => stack_setup_mail(),
    'accounts' => stack_setup_accounts(),
    'oauth' => stack_setup_oauth(),
    default => throw new \InvalidArgumentException("Étape inconnue : $stack_step"),
  };
}
