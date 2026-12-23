<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\consumers\Entity\Consumer;
use Drupal\simple_oauth\Entity\Oauth2Scope;
use Drupal\simple_oauth\Oauth2ScopeInterface;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * Secret of the OAuth clients that have one, after drush updb (Redmine #72406).
 *
 * Simple_oauth 6 handles the secret of a client by its confidential flag. The
 * post update makes confidential the clients that have a secret, so that
 * their secret is checked as with simple_oauth 5; a client without secret
 * stays public.
 *
 * Requests go over HTTP to /oauth/token, as a front sends them.
 *
 * @group vactory_decoupled
 */
class PublicClientSecretUpdateTest extends VactoryExistingSiteBase {

  use OauthHttpTrait;

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = [
    'vactory_decoupled',
    'simple_oauth',
    'consumers',
    'jsonapi',
  ];

  /**
   * Name of the post update.
   */
  private const UPDATE = 'vactory_decoupled_post_update_confidential_clients_with_secret';

  /**
   * Password of the test account, generated for each test.
   *
   * @var string
   */
  private string $password;

  /**
   * The test account, also default user of the client.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->password = $this->randomMachineName(24);
    $scope = $this->createClientCredentialsScope();
    $this->setUpOauth(['client_credentials', 'password', 'refresh_token'], [], [$scope]);
    $this->account = $this->createUser([], NULL, FALSE, ['pass' => $this->password]);
    $this->loadConsumer($this->clientId)
      ->set('user_id', $this->account->id())
      ->save();
    // A site updated from simple_oauth 5: the client has a secret and is
    // not confidential. Written in the database, as saving the client would
    // make it confidential again (Redmine #72407).
    \Drupal::database()->update('consumer_field_data')
      ->fields(['confidential' => 0])
      ->condition('client_id', $this->clientId)
      ->execute();
    \Drupal::entityTypeManager()->getStorage('consumer')->resetCache();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * After drush updb, a wrong or missing secret is refused again.
   */
  public function testWrongSecretRefusedAfterUpdb(): void {
    $this->drush('updb -y');

    // As with simple_oauth 5: 401 for a wrong secret. Without secret,
    // simple_oauth 6 answers 400 (invalid_request) to a confidential client.
    $wrong = $this->tokenWithSecret('password', $this->randomMachineName(24));
    $this->assertSame(401, $wrong['status'], $this->describe($wrong));
    $this->assertSame('invalid_client', $wrong['body']['error'] ?? NULL);
    $missing = $this->tokenWithSecret('password', NULL);
    $this->assertContains($missing['status'], [400, 401], $this->describe($missing));
    $this->assertArrayNotHasKey('access_token', $missing['body']);

    // The right secret still issues and refreshes tokens.
    $token = $this->passwordToken($this->account->getAccountName(), $this->password);
    $this->assertSame(200, $token['status'], $this->describe($token));
    $refresh = $this->frontRefresh($token['body']['refresh_token']);
    $this->assertSame(200, $refresh['status'], $this->describe($refresh));
    $wrong_refresh = $this->post('/oauth/token', [
      'grant_type' => 'refresh_token',
      'client_id' => $this->clientId,
      'client_secret' => $this->randomMachineName(24),
      'refresh_token' => $refresh['body']['refresh_token'],
    ]);
    $this->assertSame(401, $wrong_refresh['status'], $this->describe($wrong_refresh));
  }

  /**
   * After drush updb, client credentials with the right secret work again.
   */
  public function testClientCredentialsAfterUpdb(): void {
    $this->drush('updb -y');

    $token = $this->tokenWithSecret('client_credentials', $this->clientSecret);
    $this->assertSame(200, $token['status'], $this->describe($token));
    $this->assertNotEmpty($token['body']['access_token']);
  }

  /**
   * A client without secret, or with an empty one, stays public.
   */
  public function testClientsWithoutSecretUnchanged(): void {
    $no_secret = $this->createPublicConsumer(NULL);
    $empty_secret = $this->createPublicConsumer('');

    $this->drush('updb -y');

    $this->assertTrue((bool) $this->loadConsumer($this->clientId)->get('confidential')->value, 'The client with a secret is confidential.');
    $this->assertFalse((bool) $this->loadConsumer($no_secret)->get('confidential')->value, 'A client without secret stays public.');
    $this->assertFalse((bool) $this->loadConsumer($empty_secret)->get('confidential')->value, 'A client with an empty secret stays public.');

    // It still gets a token with its id alone.
    $this->clientId = $no_secret;
    $public = $this->tokenWithSecret('password', NULL);
    $this->assertSame(200, $public['status'], $this->describe($public));
  }

  /**
   * Run again, the update changes nothing; it names the clients, no secret.
   */
  public function testUpdateIsIdempotentAndNamesClients(): void {
    \Drupal::moduleHandler()->loadInclude('vactory_decoupled', 'php', 'vactory_decoupled.post_update');
    $label = $this->loadConsumer($this->clientId)->label();

    $message = (string) vactory_decoupled_post_update_confidential_clients_with_secret();
    $this->assertStringContainsString($label, $message);
    $this->assertStringNotContainsString($this->clientSecret, $message);
    $this->assertTrue((bool) $this->loadConsumer($this->clientId)->get('confidential')->value);

    $again = (string) vactory_decoupled_post_update_confidential_clients_with_secret();
    $this->assertStringNotContainsString($label, $again);
  }

  /**
   * Requests a token with the given secret (NULL: no secret sent).
   */
  private function tokenWithSecret(string $grant_type, ?string $secret): array {
    $form = ['grant_type' => $grant_type, 'client_id' => $this->clientId];
    if ($grant_type === 'password') {
      $form += [
        'username' => $this->account->getAccountName(),
        'password' => $this->password,
      ];
    }
    if ($secret !== NULL) {
      $form['client_secret'] = $secret;
    }
    return $this->post('/oauth/token', $form);
  }

  /**
   * Status and error of a token response, without any token.
   */
  private function describe(array $response): string {
    $body = $response['body'];
    return json_encode([
      'status' => $response['status'],
      'error' => $body['error'] ?? NULL,
      'token issued' => isset($body['access_token']),
    ]);
  }

  /**
   * Creates a public client, without secret (NULL) or with an empty one.
   *
   * @return string
   *   Client id.
   */
  private function createPublicConsumer(?string $secret): string {
    $client_id = 'test_' . strtolower($this->randomMachineName(12));
    $values = [
      'label' => 'Test ' . $client_id,
      'client_id' => $client_id,
      'confidential' => FALSE,
      'grant_types' => ['password', 'refresh_token'],
    ];
    if ($secret !== NULL) {
      $values['secret'] = $secret;
    }
    $consumer = Consumer::create($values);
    $consumer->save();
    $this->markEntityForCleanup($consumer);
    return $client_id;
  }

  /**
   * Loads a client by its id, uncached.
   */
  private function loadConsumer(string $client_id): Consumer {
    $storage = \Drupal::entityTypeManager()->getStorage('consumer');
    $storage->resetCache();
    $consumers = $storage->loadByProperties(['client_id' => $client_id]);
    $consumer = reset($consumers);
    $this->assertInstanceOf(Consumer::class, $consumer);
    return $consumer;
  }

  /**
   * Runs drush updb on the site, as after a deployment.
   *
   * The post update is marked pending first: it may have run already on the
   * site under test.
   */
  private function drush(string $command): void {
    $post_updates = \Drupal::keyValue('post_update');
    $post_updates->set('existing_updates', array_values(array_diff($post_updates->get('existing_updates', []), [self::UPDATE])));
    $candidates = [
      DRUPAL_ROOT . '/vendor/bin/drush',
      dirname(DRUPAL_ROOT) . '/vendor/bin/drush',
    ];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' ' . $command . ' 2>&1', $output, $code);
    $this->assertSame(0, $code, implode("\n", $output));
  }

  /**
   * Creates a role scope ("authenticated") open to client_credentials.
   */
  private function createClientCredentialsScope(): string {
    $id = 'cc_' . strtolower($this->randomMachineName(8));
    $scope = Oauth2Scope::create([
      'id' => $id,
      'name' => $id,
      'description' => 'Test 72406',
      'grant_types' => ['client_credentials' => ['status' => TRUE]],
      'granularity_id' => Oauth2ScopeInterface::GRANULARITY_ROLE,
      'granularity_configuration' => [Oauth2ScopeInterface::GRANULARITY_ROLE => 'authenticated'],
    ]);
    $scope->save();
    $this->markEntityForCleanup($scope);
    return $id;
  }

}
