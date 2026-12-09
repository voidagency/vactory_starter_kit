<?php

namespace Drupal\Tests\vactory_decoupled\ExistingSite;

use Drupal\consumers\Entity\Consumer;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\Tests\vactory_decoupled\Traits\OauthHttpTrait;
use Drupal\user\UserInterface;

/**
 * A client saved with a secret is confidential (Redmine #72407).
 *
 * Simple_oauth 6 checks the secret of a client only when it is confidential.
 * After drush updb (Redmine #72406), a client created or edited with a secret
 * and "Is Confidential?" unchecked must not get back to a public client whose
 * secret is not checked.
 *
 * Clients are saved through the consumer form, as an administrator does, or
 * by code; tokens are requested over HTTP on /oauth/token.
 *
 * @group vactory_decoupled
 */
class ConfidentialClientGuardTest extends VactoryExistingSiteBase {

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
   * Password of the test account, generated for each test.
   *
   * @var string
   */
  private string $password;

  /**
   * The test account.
   *
   * @var \Drupal\user\UserInterface
   */
  private UserInterface $account;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Signing keys only; the clients are created by each test.
    $this->setUpOauth();
    $this->password = $this->randomMachineName(24);
    $this->account = $this->createUser([], NULL, FALSE, ['pass' => $this->password]);
    $this->drupalLogin($this->createUser([], NULL, TRUE));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownOauth();
    parent::tearDown();
  }

  /**
   * Created in the form with a secret, unchecked: the secret is checked.
   */
  public function testCreatedWithSecretInForm(): void {
    $this->clientId = 'test_' . strtolower($this->randomMachineName(12));
    $this->clientSecret = $this->randomMachineName(24);
    $this->drupalGet('/admin/config/services/consumer/add');
    $this->submitForm([
      'label[0][value]' => 'Test ' . $this->clientId,
      'client_id[0][value]' => $this->clientId,
      'new_secret' => $this->clientSecret,
      'confidential[value]' => FALSE,
      'grant_types[password]' => TRUE,
      'grant_types[refresh_token]' => TRUE,
    ], 'Save');
    $this->markEntityForCleanup($this->loadConsumer($this->clientId));
    // The administrator is told why the box is checked again.
    $this->assertSession()->pageTextContains('it was saved as confidential');

    $this->assertSecretChecked();
  }

  /**
   * A public client without secret, given a secret in the form.
   */
  public function testSecretAddedInForm(): void {
    $consumer = $this->createPublicConsumer();
    $this->clientSecret = $this->randomMachineName(24);
    $this->drupalGet('/admin/config/services/consumer/' . $consumer->id() . '/edit');
    $this->submitForm([
      'new_secret' => $this->clientSecret,
      'confidential[value]' => FALSE,
    ], 'Save');

    $this->assertSecretChecked();
  }

  /**
   * Saved by code with a secret and confidential unset.
   */
  public function testSavedByCodeWithSecret(): void {
    $consumer = $this->createPublicConsumer();
    $this->clientSecret = $this->randomMachineName(24);
    $consumer->set('secret', $this->clientSecret)->save();

    $this->assertSecretChecked();
  }

  /**
   * A client without secret stays public, in the form and by code.
   */
  public function testClientWithoutSecretStaysPublic(): void {
    $consumer = $this->createPublicConsumer();
    $this->drupalGet('/admin/config/services/consumer/' . $consumer->id() . '/edit');
    $this->submitForm(['label[0][value]' => 'Renamed ' . $this->clientId], 'Save');
    $this->assertFalse((bool) $this->loadConsumer($this->clientId)->get('confidential')->value, 'A client without secret stays public.');

    // Empty secret set by code: still public.
    $empty = $this->createPublicConsumer('');
    $this->assertFalse((bool) $this->loadConsumer($empty->getClientId())->get('confidential')->value, 'A client with an empty secret stays public.');

    // It still gets a token with its id alone.
    $this->clientId = $consumer->getClientId();
    $token = $this->tokenWithSecret(NULL);
    $this->assertSame(200, $token['status'], $this->describe($token));
  }

  /**
   * Wrong secret refused, right secret accepted, client confidential.
   */
  private function assertSecretChecked(): void {
    $wrong = $this->tokenWithSecret($this->randomMachineName(24));
    $this->assertSame(401, $wrong['status'], $this->describe($wrong));
    $this->assertSame('invalid_client', $wrong['body']['error'] ?? NULL);
    $missing = $this->tokenWithSecret(NULL);
    $this->assertContains($missing['status'], [400, 401], $this->describe($missing));
    $this->assertArrayNotHasKey('access_token', $missing['body']);

    $right = $this->tokenWithSecret($this->clientSecret);
    $this->assertSame(200, $right['status'], $this->describe($right));
    $this->assertTrue((bool) $this->loadConsumer($this->clientId)->get('confidential')->value, 'The client with a secret is confidential.');
  }

  /**
   * Password grant for the test account (NULL: no secret sent).
   */
  private function tokenWithSecret(?string $secret): array {
    $form = [
      'grant_type' => 'password',
      'client_id' => $this->clientId,
      'username' => $this->account->getAccountName(),
      'password' => $this->password,
    ];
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
   * Creates a public client, without secret (NULL) or with the given one.
   */
  private function createPublicConsumer(?string $secret = NULL): Consumer {
    $this->clientId = 'test_' . strtolower($this->randomMachineName(12));
    $values = [
      'label' => 'Test ' . $this->clientId,
      'client_id' => $this->clientId,
      'confidential' => FALSE,
      'grant_types' => ['password', 'refresh_token'],
    ];
    if ($secret !== NULL) {
      $values['secret'] = $secret;
    }
    $consumer = Consumer::create($values);
    $consumer->save();
    $this->markEntityForCleanup($consumer);
    return $consumer;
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

}
