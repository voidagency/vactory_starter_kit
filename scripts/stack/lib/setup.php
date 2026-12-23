<?php

/**
 * @file
 * Réglages d'une instance « stack », lancé par « drush php:script ».
 *
 * Usage : drush php:script /var/www/stack/tool/setup.php -- <étape>...
 * Étapes : mail, accounts, oauth, keycloak.
 *
 * Lit les secrets dans /var/www/stack/secrets.env et ne les affiche jamais.
 * Idempotent : relancé à chaque « stack up ».
 */

use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\simple_oauth\Plugin\Oauth2GrantManager;
use Drupal\user\Entity\Role;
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
 * Scopes des rôles, comme sur un site venu de simple_oauth 5.
 *
 * La mise à jour simple_oauth_update_8604() crée un scope par rôle (même
 * nom, granularité rôle) ; vactory_decoupled_post_update_user_grant_scopes()
 * les ouvre aux grants d'un utilisateur (password, refresh_token...). Une
 * installation neuve n'a que « authenticated » : la pile crée les autres.
 */
function stack_role_scopes(): void {
  foreach (Role::loadMultiple() as $role) {
    if ($role->id() === Role::ANONYMOUS_ID || Oauth2Scope::load($role->id())) {
      continue;
    }
    Oauth2Scope::create([
      'id' => $role->id(),
      'name' => $role->id(),
      'description' => $role->label(),
      'grant_types' => ['authorization_code' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => $role->id()],
    ])->save();
  }
  \Drupal::moduleHandler()->loadInclude('vactory_decoupled', 'install');
  _vactory_decoupled_user_grant_scopes();
}

/**
 * Scopes par défaut du client du front (simple_oauth 6).
 *
 * Le scope « administrator » s'il est celui du rôle administrator ; un scope
 * du site de même nom mais d'une autre granularité n'est pas donné.
 */
function stack_front_scopes(): array {
  stack_role_scopes();
  $scope = Oauth2Scope::load('administrator');
  $role = $scope ? ($scope->get('granularity_configuration')[Oauth2ScopeInterface::GRANULARITY_ROLE] ?? NULL) : NULL;
  if ($scope && $scope->get('granularity_id') === Oauth2ScopeInterface::GRANULARITY_ROLE && $role === 'administrator') {
    return [['scope_id' => 'administrator']];
  }
  print 'oauth: scope administrator absent ou autre que celui du rôle administrator, front sans scope' . PHP_EOL;
  return [];
}

/**
 * Privilèges d'un client : rôles (simple_oauth 5) ou scopes (simple_oauth 6).
 *
 * Avec simple_oauth 5, les rôles d'un client sont donnés à tous les jetons
 * qu'il émet, quel que soit leur utilisateur : le front n'en a aucun. Avec
 * simple_oauth 6, ce sont ses scopes par défaut, limités aux rôles de
 * l'utilisateur du jeton : le front a le scope du rôle administrateur, comme
 * un site qui permet l'aperçu par le front (stack_editor voit les brouillons,
 * stack_user garde ses seuls droits). Le client n'accepte que les grants de
 * son champ grant_types : tous ceux du site, comme en simple_oauth 5.
 */
function stack_client_privileges(Consumer $consumer, bool $admin): void {
  if ($consumer->hasField('roles')) {
    $consumer->set('roles', $admin ? [['target_id' => 'administrator']] : []);
    return;
  }
  $grant_types = array_keys(Oauth2GrantManager::getAvailablePluginsAsOptions());
  $consumer->set('grant_types', $grant_types);
  $consumer->set('scopes', $admin ? [['scope_id' => stack_admin_scope($grant_types)]] : stack_front_scopes());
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

  // Le client du front ne donne à ses jetons que les droits de leur
  // utilisateur (simple_oauth 6 : scope du rôle administrateur, limité aux
  // rôles de l'utilisateur ; simple_oauth 5 : aucun rôle).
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

/**
 * Client SSO de vactory_sso sur le Keycloak de la pile (--keycloak).
 *
 * Écrit dans oauth_login_oauth2.settings si le module est actif : le module
 * lit le secret chiffré avec la clé privée du site (Utilities::decrypt), une
 * surcharge dans settings.php ne suffit pas. Navigateur vers l'adresse
 * publique, appels du site vers l'adresse du conteneur. Redmine #71573.
 */
function stack_setup_keycloak(): void {
  if (!\Drupal::moduleHandler()->moduleExists('oauth_login_oauth2')) {
    print 'keycloak: oauth_login_oauth2 inactif, client SSO non configuré (relancer « stack up <nom> » après l\'avoir activé)' . PHP_EOL;
    return;
  }
  $secrets = stack_required_secrets([
    'STACK_KC_PUBLIC_URL', 'STACK_KC_INTERNAL_URL', 'STACK_KC_REALM', 'STACK_KC_SITE_URL',
    'STACK_KC_CLIENT_ID', 'STACK_KC_CLIENT_SECRET',
  ]);
  $public = $secrets['STACK_KC_PUBLIC_URL'] . '/realms/' . $secrets['STACK_KC_REALM'] . '/protocol/openid-connect';
  $internal = $secrets['STACK_KC_INTERNAL_URL'] . '/realms/' . $secrets['STACK_KC_REALM'] . '/protocol/openid-connect';
  $utilities = '\Drupal\oauth_login_oauth2\Utilities';
  $secret = method_exists($utilities, 'encrypt') ? $utilities::encrypt($secrets['STACK_KC_CLIENT_SECRET']) : $secrets['STACK_KC_CLIENT_SECRET'];
  $config = \Drupal::configFactory()->getEditable('oauth_login_oauth2.settings');
  foreach ([
    'miniorange_oauth_enable_login_with_oauth' => TRUE,
    'miniorange_oauth_send_with_header_oauth' => FALSE,
    'miniorange_oauth_send_with_body_oauth' => TRUE,
    'miniorange_oauth_login_config_status' => 'review_config',
    'miniorange_oauth_login_config_application' => 'Keycloak',
    'miniorange_auth_client_app_name' => 'Keycloak',
    'miniorange_auth_client_display_link' => 'Login with Keycloak',
    'miniorange_auth_client_callback_uri' => $secrets['STACK_KC_SITE_URL'] . '/mo_login',
    'miniorange_auth_client_client_id' => $secrets['STACK_KC_CLIENT_ID'],
    'miniorange_auth_client_client_secret' => $secret,
    'miniorange_auth_client_scope' => 'openid email profile',
    'miniorange_auth_client_authorize_endpoint' => $public . '/auth',
    'miniorange_auth_client_access_token_ep' => $internal . '/token',
    'miniorange_auth_client_user_info_ep' => $internal . '/userinfo',
    'miniorange_oauth_client_email_attr_val' => 'email',
  ] as $key => $value) {
    $config->set($key, $value);
  }
  $config->save();
  print 'keycloak: client SSO de vactory_sso (' . $secrets['STACK_KC_CLIENT_ID'] . ')' . PHP_EOL;
}

foreach ($stack_steps as $stack_step) {
  match ($stack_step) {
    'mail' => stack_setup_mail(),
    'accounts' => stack_setup_accounts(),
    'oauth' => stack_setup_oauth(),
    'keycloak' => stack_setup_keycloak(),
    default => throw new \InvalidArgumentException("Étape inconnue : $stack_step"),
  };
}
