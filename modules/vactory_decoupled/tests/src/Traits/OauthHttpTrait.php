<?php

namespace Drupal\Tests\vactory_decoupled\Traits;

use Drupal\consumers\Entity\Consumer;

/**
 * OAuth client, signing keys and HTTP helpers for ExistingSite tests.
 *
 * Requests go over HTTP to the site under test, as a front would send them.
 * Used by classes extending VactoryExistingSiteBase (modifyConfigValue()).
 */
trait OauthHttpTrait {

  /**
   * Client id of the test consumer.
   */
  protected string $clientId = '';

  /**
   * Client secret of the test consumer.
   */
  protected string $clientSecret = '';

  /**
   * Directory of the signing keys generated for the test.
   */
  protected string $oauthKeysDir = '';

  /**
   * Generates signing keys and a confidential consumer without roles.
   *
   * @param string[] $grant_types
   *   Grants of the consumer. Set only when the consumer has the field
   *   (simple_oauth 6); simple_oauth 5 accepts every enabled grant.
   * @param string[] $roles
   *   Roles of the consumer, given to the tokens it issues.
   */
  protected function setUpOauth(array $grant_types = ['password', 'refresh_token'], array $roles = []): void {
    if (!$this->oauthKeysDir) {
      $this->oauthKeysDir = DRUPAL_ROOT . '/test-oauth-keys-' . $this->randomMachineName(8);
      mkdir($this->oauthKeysDir, 0700, TRUE);
      $key = openssl_pkey_new([
        'private_key_bits' => 2048,
        'private_key_type' => OPENSSL_KEYTYPE_RSA,
      ]);
      openssl_pkey_export($key, $private);
      file_put_contents($this->oauthKeysDir . '/private.key', $private);
      file_put_contents($this->oauthKeysDir . '/public.key', openssl_pkey_get_details($key)['key']);
      chmod($this->oauthKeysDir . '/private.key', 0600);
      chmod($this->oauthKeysDir . '/public.key', 0644);
      $this->modifyConfigValue('simple_oauth.settings', 'public_key', $this->oauthKeysDir . '/public.key');
      $this->modifyConfigValue('simple_oauth.settings', 'private_key', $this->oauthKeysDir . '/private.key');
    }

    $this->clientId = 'test_' . strtolower($this->randomMachineName(12));
    $this->clientSecret = $this->randomMachineName(24);
    $values = [
      'label' => 'Test ' . $this->clientId,
      'client_id' => $this->clientId,
      'secret' => $this->clientSecret,
      'confidential' => TRUE,
      'roles' => $roles,
    ];
    $consumer = Consumer::create($values);
    if ($consumer->hasField('grant_types')) {
      $consumer->set('grant_types', $grant_types);
    }
    $consumer->save();
    $this->markEntityForCleanup($consumer);
  }

  /**
   * Removes the signing keys.
   */
  protected function tearDownOauth(): void {
    if ($this->oauthKeysDir) {
      $this->removeDirectory($this->oauthKeysDir);
    }
  }

  /**
   * Password grant for the account, on /oauth/token.
   */
  protected function passwordToken(string $name, string $password): array {
    return $this->post('/oauth/token', [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'client_secret' => $this->clientSecret,
      'username' => $name,
      'password' => $password,
    ]);
  }

  /**
   * Sends a form POST and returns ['status' => int, 'body' => array].
   */
  protected function post(string $path, array $form, array $headers = []): array {
    return $this->request('POST', $path, [
      'form_params' => $form,
      'headers' => $headers + ['Accept' => 'application/json'],
    ]);
  }

  /**
   * Sends a GET with a Bearer token (or none) and returns status and body.
   */
  protected function bearerGet(string $path, ?string $token, array $headers = []): array {
    if ($token !== NULL) {
      $headers['Authorization'] = 'Bearer ' . $token;
    }
    return $this->request('GET', $path, ['headers' => $headers + ['Accept' => 'application/json']]);
  }

  /**
   * Sends a JSON:API PATCH with a Bearer token.
   */
  protected function jsonApiPatch(string $path, string $token, array $document): array {
    return $this->request('PATCH', $path, [
      'headers' => [
        'Authorization' => 'Bearer ' . $token,
        'Content-Type' => 'application/vnd.api+json',
        'Accept' => 'application/vnd.api+json',
      ],
      'body' => json_encode($document),
    ]);
  }

  /**
   * Sends a request to the site and returns its status and decoded body.
   */
  protected function request(string $method, string $path, array $options): array {
    $url = str_starts_with($path, 'http') ? $path : $this->baseUrl . $path;
    $response = \Drupal::httpClient()->request($method, $url, $options + ['http_errors' => FALSE]);
    $raw = (string) $response->getBody();
    return [
      'status' => $response->getStatusCode(),
      'body' => json_decode($raw, TRUE) ?? [],
      'raw' => $raw,
    ];
  }

}
