<?php

/**
 * @file
 * Réglages d'une instance « stack » (scripts/stack du profil).
 *
 * Inclus en dernier par le settings.php de la copie du site : il l'emporte
 * sur les réglages copiés. Ne concerne que l'instance.
 */

$databases['default']['default'] = [
  'database' => 'db',
  'username' => 'db',
  'password' => 'db',
  'host' => 'db',
  'port' => 3306,
  'driver' => 'mysql',
  'prefix' => '',
  'collation' => 'utf8mb4_general_ci',
];

$settings['trusted_host_patterns'] = [
  '^.+\.ddev\.site$',
  '^localhost$',
  '^web$',
  '^127\.0\.0\.1$',
];
$settings['file_temp_path'] = '/tmp';
$settings['file_private_path'] = 'sites/default/private';

// Pas de téléchargement de traductions (comme la CI).
$config['locale.settings']['translation']['import_enabled'] = FALSE;
$config['locale.settings']['translation']['use_source'] = 'local';

// Caches comme en CI (Redmine #72453) : le settings.local.php copié du projet
// source peut couper le cache de rendu (bin nul) et ajouter
// development.services.yml (Twig debug) ; la CI n'en a pas. Les tests
// ExistingSite voient alors les défauts de cache que la CI voit. Avec
// « stack up <nom> --no-cache », services.stack.no-cache.yml est présent :
// caches de rendu, de page et de page dynamique coupés, Twig debug.
$settings['container_yamls'] = array_values(array_filter(
  $settings['container_yamls'] ?? [],
  static fn ($file) => basename($file) !== 'development.services.yml',
));
$stack_bins = ['render', 'page', 'dynamic_page_cache'];
$settings['cache']['bins'] = array_diff_key($settings['cache']['bins'] ?? [], array_flip($stack_bins));
$stack_no_cache = __DIR__ . '/services.stack.no-cache.yml';
if (is_readable($stack_no_cache)) {
  $settings['cache']['bins'] += array_fill_keys($stack_bins, 'cache.backend.null');
  $settings['container_yamls'][] = $stack_no_cache;
}
unset($stack_no_cache, $stack_bins);

// Front de l'instance (vide sans --front).
$settings['BASE_FRONTEND_URL'] = getenv('BASE_FRONTEND_URL') ?: NULL;
$settings['FRONTEND_CACHE_KEY'] = NULL;

// Secrets de l'instance, montés en lecture seule.
$stack_env = [];
$stack_secrets_file = '/var/www/stack/secrets.env';
if (is_readable($stack_secrets_file)) {
  foreach (file($stack_secrets_file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $stack_line) {
    if ($stack_line[0] !== '#' && str_contains($stack_line, '=')) {
      [$stack_key, $stack_value] = explode('=', $stack_line, 2);
      $stack_env[$stack_key] = $stack_value;
    }
  }
}
if (isset($stack_env['FRONTEND_CACHE_KEY'])) {
  $settings['FRONTEND_CACHE_KEY'] = $stack_env['FRONTEND_CACHE_KEY'];
}

// Keycloak partagé des instances (« stack up <nom> --keycloak », Redmine
// #71573). Adresse publique (navigateur, émetteur des jetons) et adresse
// vue du conteneur (host.docker.internal) pour les appels du serveur.
if (!empty($stack_env['STACK_KC_CLIENT_SECRET']) && !empty($stack_env['STACK_KC_PUBLIC_URL'])) {
  $stack_kc_public = $stack_env['STACK_KC_PUBLIC_URL'] . '/realms/' . $stack_env['STACK_KC_REALM'];
  $stack_kc_internal = $stack_env['STACK_KC_INTERNAL_URL'] . '/realms/' . $stack_env['STACK_KC_REALM'];
  $settings['KEYCLOAK_ISSUER'] = $stack_kc_public;
  $settings['KEYCLOAK_JWKS_URI'] = $stack_kc_internal . '/protocol/openid-connect/certs';
  // Jetons des tests : client public de l'instance (azp).
  $settings['KEYCLOAK_AUDIENCE'] = $stack_env['STACK_KC_API_CLIENT_ID'];
  // Tests ExistingSite du chemin Keycloak (KeycloakBrowserTrait).
  $settings['vactory_test_keycloak'] = [
    'token_url' => $stack_kc_internal . '/protocol/openid-connect/token',
    'client_id' => $stack_env['STACK_KC_API_CLIENT_ID'],
    'server_url' => $stack_env['STACK_KC_INTERNAL_URL'],
    'frontend_url' => $stack_env['STACK_KC_PUBLIC_URL'],
    'realm' => $stack_env['STACK_KC_REALM'],
    'confidential_client' => [$stack_env['STACK_KC_CLIENT_ID'], $stack_env['STACK_KC_CLIENT_SECRET']],
    'users' => [
      'verified' => [$stack_env['STACK_KC_USER_VERIFIED'], $stack_env['STACK_KC_USER_VERIFIED_PASSWORD']],
      'unverified' => [$stack_env['STACK_KC_USER_UNVERIFIED'], $stack_env['STACK_KC_USER_UNVERIFIED_PASSWORD']],
    ],
  ];
  // Connexion SSO (vactory_sso, oauth_login_oauth2), prise en compte dès
  // que le module est actif. Surcharge : rien n'est écrit dans la base ; le
  // formulaire du module montre les valeurs enregistrées, pas celles-ci.
  $stack_kc_oidc = $stack_kc_internal . '/protocol/openid-connect';
  $config['oauth_login_oauth2.settings'] = [
    'miniorange_oauth_enable_login_with_oauth' => TRUE,
    'miniorange_oauth_send_with_header_oauth' => FALSE,
    'miniorange_oauth_send_with_body_oauth' => TRUE,
    'miniorange_oauth_login_config_status' => 'review_config',
    'miniorange_oauth_login_config_application' => 'Keycloak',
    'miniorange_auth_client_app_name' => 'Keycloak',
    'miniorange_auth_client_display_link' => 'Login with Keycloak',
    'miniorange_auth_client_callback_uri' => $stack_env['STACK_KC_SITE_URL'] . '/mo_login',
    'miniorange_auth_client_client_id' => $stack_env['STACK_KC_CLIENT_ID'],
    'miniorange_auth_client_client_secret' => $stack_env['STACK_KC_CLIENT_SECRET'],
    'miniorange_auth_client_scope' => 'openid email profile',
    'miniorange_auth_client_authorize_endpoint' => $stack_kc_public . '/protocol/openid-connect/auth',
    'miniorange_auth_client_access_token_ep' => $stack_kc_oidc . '/token',
    'miniorange_auth_client_user_info_ep' => $stack_kc_oidc . '/userinfo',
    'miniorange_oauth_client_email_attr_val' => 'email',
  ] + ($config['oauth_login_oauth2.settings'] ?? []);
  unset($stack_kc_public, $stack_kc_internal, $stack_kc_oidc);
}
unset($stack_secrets_file, $stack_line, $stack_key, $stack_value, $stack_env);

// Réglages locaux de l'instance (scripts/stack/keycloak-test-settings…).
if (is_readable(__DIR__ . '/settings.stack.local.php')) {
  include __DIR__ . '/settings.stack.local.php';
}
