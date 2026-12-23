<?php

namespace Drupal\Tests\vactory_decoupled\Traits;

use Drupal\Core\Site\Settings;
use GuzzleHttp\Cookie\CookieJar;

/**
 * Browser-like login through a real test Keycloak, over HTTP.
 *
 * Follows the redirects by hand: the Drupal site with one cookie jar, the
 * Keycloak login form with another. Keycloak publishes its pages under its
 * frontend address (KC_HOSTNAME, e.g. http://localhost:8080), not reachable
 * from the test container: those URLs are sent to the server address.
 *
 * Settings: vactory_test_keycloak (see scripts/stack/keycloak-test-settings).
 */
trait KeycloakBrowserTrait {

  /**
   * Test Keycloak settings, or skips the test.
   */
  protected function keycloakSettings(): array {
    $settings = Settings::get('vactory_test_keycloak', []);
    if (empty($settings['confidential_client'])) {
      $this->markTestSkipped('No test Keycloak (setting vactory_test_keycloak, see scripts/stack/keycloak-test-settings).');
    }
    return $settings;
  }

  /**
   * Starts a login on the site and signs in on Keycloak.
   *
   * @param string $start
   *   Site path that redirects to Keycloak.
   * @param string $user
   *   Test user key: verified or unverified.
   * @param \GuzzleHttp\Cookie\CookieJar $site_jar
   *   Cookies of the site (session after the login).
   *
   * @return array
   *   Statuses and locations of the site responses after Keycloak, the last
   *   one first: ['status' => int, 'location' => string, 'chain' => array].
   */
  protected function keycloakLogin(string $start, string $user, CookieJar $site_jar): array {
    $kc = $this->keycloakSettings();
    $kc_jar = new CookieJar();
    $chain = [];
    // Site redirects first (language prefix), then Keycloak.
    $location = $this->baseUrl . $start;
    for ($i = 0; $i < 5 && str_starts_with($location, $this->baseUrl); $i++) {
      $hop = $this->hop('GET', $location, $site_jar);
      $chain[] = $hop->getStatusCode() . ' ' . $location;
      $location = $this->absolute($hop->getHeaderLine('Location'));
    }
    $this->assertStringContainsString('/realms/' . $kc['realm'] . '/protocol/openid-connect/auth', $location, "The site redirects to Keycloak:\n" . implode("\n", $chain));

    $page = $this->hop('GET', $this->toKeycloakServer($location), $kc_jar);
    $this->assertSame(200, $page->getStatusCode(), 'Keycloak login page.');
    preg_match('/<form[^>]+id="kc-form-login"[^>]+action="([^"]+)"/', (string) $page->getBody(), $m);
    $this->assertNotEmpty($m[1] ?? NULL, 'Keycloak login form.');

    [$name, $password] = $kc['users'][$user];
    $posted = $this->hop('POST', $this->toKeycloakServer(html_entity_decode($m[1])), $kc_jar, [
      'username' => $name,
      'password' => $password,
      'credentialId' => '',
    ]);
    $back = $posted->getHeaderLine('Location');
    $this->assertStringStartsWith($this->baseUrl, $back, 'Keycloak sends back to the site.');

    // Back on the site: follow its redirects.
    $url = $back;
    for ($i = 0; $i < 5 && $url && str_starts_with($url, $this->baseUrl); $i++) {
      $response = $this->hop('GET', $url, $site_jar);
      $url = $this->absolute($response->getHeaderLine('Location'));
      $chain[] = $response->getStatusCode() . ' ' . preg_replace('/([?&](code|state|session_state|iss)=)[^&]+/', '$1…', $url);
    }
    return [
      'status' => $response->getStatusCode(),
      'location' => $url,
      'chain' => $chain,
      'body' => (string) $response->getBody(),
    ];
  }

  /**
   * Whether the site session of the jar is logged in.
   */
  protected function siteLoggedIn(CookieJar $jar): bool {
    $response = $this->hop('GET', $this->baseUrl . '/user/login_status?_format=json', $jar, NULL, TRUE);
    return trim((string) $response->getBody()) === '1';
  }

  /**
   * One request, without following redirects (unless asked).
   */
  protected function hop(string $method, string $url, CookieJar $jar, ?array $form = NULL, bool $follow = FALSE) {
    $options = ['cookies' => $jar, 'http_errors' => FALSE, 'allow_redirects' => $follow];
    if ($form !== NULL) {
      $options['form_params'] = $form;
    }
    return \Drupal::httpClient()->request($method, $url, $options);
  }

  /**
   * Makes a site-relative Location absolute.
   */
  protected function absolute(string $location): string {
    return str_starts_with($location, '/') ? $this->baseUrl . $location : $location;
  }

  /**
   * Rewrites a Keycloak frontend URL to its server address.
   */
  protected function toKeycloakServer(string $url): string {
    $kc = $this->keycloakSettings();
    return str_replace($kc['frontend_url'], $kc['server_url'], $url);
  }

}
