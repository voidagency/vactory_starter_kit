<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Shared Keycloak of the scripts/stack instances (Redmine #71573).
 *
 * "stack up <name> --keycloak" registers the instance in a shared test
 * Keycloak and stores its client secret and test passwords in the secrets.env
 * of the instance. The site reads them through settings.stack.php: Keycloak
 * settings, test settings and the SSO client. The registration itself is
 * checked on a running stack (docs/dev-stack.md) ; this test keeps the
 * settings, the memory guard and the removal in place.
 *
 * @group vactory_core
 */
class StackKeycloakTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Returns the directory of scripts/stack, absent from the Composer package.
   */
  private function stack(): string {
    return $this->requireRepositoryPath('scripts/stack');
  }

  /**
   * Temporary directory.
   */
  private string $dir;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->dir = sys_get_temp_dir() . '/vsk-keycloak-' . bin2hex(random_bytes(4));
    mkdir($this->dir);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (glob($this->dir . '/*') as $file) {
      unlink($file);
    }
    rmdir($this->dir);
    parent::tearDown();
  }

  /**
   * Runs settings.stack.php with the given secrets.env content.
   *
   * @return array
   *   [$settings, $config] as left by the file.
   */
  private function stackSettings(string $secrets): array {
    file_put_contents($this->dir . '/secrets.env', $secrets);
    $template = file_get_contents($this->stack() . '/templates/settings.stack.php');
    $this->assertStringContainsString("'/var/www/stack/secrets.env'", $template);
    file_put_contents($this->dir . '/settings.stack.php', str_replace("'/var/www/stack/secrets.env'", var_export($this->dir . '/secrets.env', TRUE), $template));
    return (static function (string $file): array {
      $settings = [];
      $config = [];
      include $file;
      return [$settings, $config];
    })($this->dir . '/settings.stack.php');
  }

  /**
   * Secrets of an instance registered with --keycloak.
   */
  private function keycloakSecrets(): string {
    return implode("\n", [
      "# Secrets de l'instance stack « kc1 ».",
      'FRONTEND_CACHE_KEY=cache-key',
      'STACK_KC_PUBLIC_URL=http://localhost:8080',
      'STACK_KC_INTERNAL_URL=http://host.docker.internal:8080',
      'STACK_KC_REALM=vactory-test',
      'STACK_KC_SITE_URL=https://vsk-kc1.ddev.site',
      'STACK_KC_CLIENT_ID=vsk-kc1',
      'STACK_KC_API_CLIENT_ID=vsk-kc1.api',
      'STACK_KC_USER_VERIFIED=kc1-verified',
      'STACK_KC_USER_UNVERIFIED=kc1-unverified',
      'STACK_KC_CLIENT_SECRET=client-secret',
      'STACK_KC_USER_VERIFIED_PASSWORD=pw-verified',
      'STACK_KC_USER_UNVERIFIED_PASSWORD=pw-unverified',
    ]) . "\n";
  }

  /**
   * Public address for the issuer, container address for server calls.
   */
  public function testKeycloakSettingsFromSecrets(): void {
    [$settings, $config] = $this->stackSettings($this->keycloakSecrets());
    $this->assertSame('cache-key', $settings['FRONTEND_CACHE_KEY']);
    $this->assertSame('http://localhost:8080/realms/vactory-test', $settings['KEYCLOAK_ISSUER']);
    $this->assertSame('http://host.docker.internal:8080/realms/vactory-test/protocol/openid-connect/certs', $settings['KEYCLOAK_JWKS_URI']);
    $this->assertSame('vsk-kc1.api', $settings['KEYCLOAK_AUDIENCE']);

    $test = $settings['vactory_test_keycloak'];
    $this->assertSame('http://host.docker.internal:8080/realms/vactory-test/protocol/openid-connect/token', $test['token_url']);
    $this->assertSame('vsk-kc1.api', $test['client_id']);
    $this->assertSame('http://host.docker.internal:8080', $test['server_url']);
    $this->assertSame('http://localhost:8080', $test['frontend_url']);
    $this->assertSame('vactory-test', $test['realm']);
    $this->assertSame(['vsk-kc1', 'client-secret'], $test['confidential_client']);
    $this->assertSame(['kc1-verified', 'pw-verified'], $test['users']['verified']);
    $this->assertSame(['kc1-unverified', 'pw-unverified'], $test['users']['unverified']);

    // SSO client of vactory_sso: written by setup.php (secret encrypted
    // with the private key of the site), not overridden here.
    $this->assertArrayNotHasKey('oauth_login_oauth2.settings', $config);
  }

  /**
   * Without --keycloak, nothing Keycloak is set.
   */
  public function testNoKeycloakWithoutOption(): void {
    [$settings, $config] = $this->stackSettings("FRONTEND_CACHE_KEY=cache-key\nSTACK_USER_NAME=stack_user\n");
    $this->assertSame('cache-key', $settings['FRONTEND_CACHE_KEY']);
    foreach (['KEYCLOAK_ISSUER', 'KEYCLOAK_JWKS_URI', 'KEYCLOAK_AUDIENCE', 'vactory_test_keycloak'] as $key) {
      $this->assertArrayNotHasKey($key, $settings);
    }
    $this->assertArrayNotHasKey('oauth_login_oauth2.settings', $config);
  }

  /**
   * The realm template has no client, account nor secret.
   *
   * Clients and accounts are per instance, created by "stack up --keycloak"
   * with the secrets of the instance.
   */
  public function testRealmTemplateHasNoSecret(): void {
    $realm = json_decode(file_get_contents($this->stack() . '/templates/keycloak-realm.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('vactory-test', $realm['realm']);
    foreach (['clients', 'users', 'roles'] as $key) {
      $this->assertArrayNotHasKey($key, $realm);
    }
    $this->assertDoesNotMatchRegularExpression('/secret|password|credential/i', json_encode($realm));
  }

  /**
   * Version pinned, memory guard, removal of the client by "stack rm".
   */
  public function testScriptPinsGuardsAndCleans(): void {
    $script = file_get_contents($this->stack() . '/stack');
    $this->assertSame(1, preg_match('#^KC_IMAGE="\$\{VACTORY_STACK_KEYCLOAK_IMAGE:-quay\.io/keycloak/keycloak:(\d+\.\d+\.\d+)\}"$#m', $script), 'Keycloak image pinned to an exact version.');
    $this->assertStringContainsString('check_docker_memory "Démarrage de Keycloak" "$KC_MB"', $script, 'Keycloak memory counted by the memory guard.');
    $this->assertStringContainsString('need=$((need + extra))', $script);
    // remove_instance (stack rm and the cleanup of a failed up) removes the
    // clients and accounts of the instance before its directory.
    $this->assertSame(1, preg_match('/^remove_instance\(\) \{(.*?)^\}/ms', $script, $m));
    $unregister = strpos($m[1], 'keycloak_unregister "$name"');
    $this->assertNotFalse($unregister, 'remove_instance calls keycloak_unregister.');
    $this->assertGreaterThan($unregister, strpos($m[1], 'rm -rf "${inst:?}"'));
    // SSO client written by setup.php on "stack up" of a --keycloak instance:
    // public address for the browser, container address for the site, secret
    // encrypted as oauth_login_oauth2 reads it (Utilities::decrypt).
    $this->assertStringContainsString('[ "$(meta_get "$1" KEYCLOAK)" != 1 ] || steps="$steps keycloak"', $script);
    $setup = file_get_contents($this->stack() . '/lib/setup.php');
    $this->assertStringContainsString("'keycloak' => stack_setup_keycloak(),", $setup);
    $this->assertStringContainsString("\$utilities::encrypt(\$secrets['STACK_KC_CLIENT_SECRET'])", $setup);
    $this->assertStringContainsString("'miniorange_auth_client_authorize_endpoint' => \$public . '/auth'", $setup);
    $this->assertStringContainsString("'miniorange_auth_client_access_token_ep' => \$internal . '/token'", $setup);
    $this->assertStringContainsString("'miniorange_auth_client_user_info_ep' => \$internal . '/userinfo'", $setup);
    // Secrets never printed: the helper prints names and counts only.
    $helper = file_get_contents($this->stack() . '/lib/keycloak.py');
    $this->assertDoesNotMatchRegularExpression("/print\\([^)]*(SECRET|PASSWORD|access_token)/", $helper);
    // Test accounts keep their id ("sub") across a new realm: the site
    // refuses another id for an account already linked (vactory_decoupled).
    $this->assertStringContainsString("'id': user_id(username),", $helper);
    $this->assertStringContainsString("uuid.uuid5(", $helper);
    $this->assertStringContainsString("'/partialImport'", $helper);
    // Client ids of two instances never collide: the suffix of the public
    // client has a character refused in an instance name ("vsk-a-api" would
    // be the site client of the instance "a-api").
    $this->assertSame(1, preg_match("/^API_SUFFIX = '([^']+)'$/m", $helper, $suffix));
    $this->assertDoesNotMatchRegularExpression('/^[a-z0-9-]*$/', $suffix[1]);
    $this->assertSame(1, preg_match("/grep -Eq '\\^\\[a-z0-9-\\]\\{1,20\\}\\$'/", $script), 'Instance names: a-z, 0-9 and "-" only.');
  }

}
