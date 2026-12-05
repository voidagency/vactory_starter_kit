<?php

namespace Drupal\Tests\vactory_decoupled_espace_prive\ExistingSite;

use Drupal\Core\Url;
use Drupal\user\UserInterface;
use Drupal\webform\Entity\Webform;
use weitzman\DrupalTestTraits\ExistingSiteBase;
use weitzman\DrupalTestTraits\Mail\MailCollectionTrait;

/**
 * Registration through /_webform when only administrators create accounts.
 *
 * The front registers with the decoupled webform
 * "vactory_espace_prive_register", posted to /_webform. The test posts to the
 * route itself, as the front does, with "Who can register accounts?" set to
 * "Administrators only" (user.settings:register = admin_only).
 *
 * Redmine #71800.
 *
 * @see vactory_decoupled_espace_prive_decoupled_webform_data_presubmit_alter()
 * @see \Drupal\vactory_decoupled_webform\Controller\WebformController::index()
 *
 * @group vactory_decoupled
 * @group vactory_decoupled_espace_prive
 */
class RegistrationClosedTest extends ExistingSiteBase {

  use MailCollectionTrait;

  /**
   * Settings changed by the test, restored in tearDown().
   *
   * @var array
   */
  protected $originalConfig = [];

  /**
   * Mail of the account the test tries to register.
   *
   * @var string
   */
  protected $mail;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!\Drupal::moduleHandler()->moduleExists('vactory_decoupled_espace_prive')
      || !Webform::load('vactory_espace_prive_register')) {
      $this->markTestSkipped('vactory_decoupled_espace_prive or its registration webform is not installed on this site.');
    }
    foreach (['user.settings', 'vactory_decoupled.settings'] as $name) {
      $this->originalConfig[$name] = \Drupal::config($name)->getRawData();
    }
    // /_webform is protected by reCAPTCHA by default: the test posts without
    // a reCAPTCHA token, like a replay on a test copy.
    \Drupal::configFactory()->getEditable('vactory_decoupled.settings')
      ->set('routes', '')
      ->save();
    $this->mail = strtolower('ep_closed_' . $this->randomMachineName(8)) . '@example.com';
    $this->startMailCollection();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    if ($this->originalConfig) {
      $accounts = \Drupal::entityTypeManager()->getStorage('user')
        ->loadByProperties(['mail' => $this->mail]);
      foreach ($accounts as $account) {
        $account->delete();
      }
      foreach ($this->originalConfig as $name => $data) {
        \Drupal::configFactory()->getEditable($name)->setData($data)->save();
      }
      $this->restoreMailSettings();
    }
    parent::tearDown();
  }

  /**
   * Sets who can register accounts.
   */
  protected function setRegister(string $mode): void {
    \Drupal::configFactory()->getEditable('user.settings')
      ->set('register', $mode)
      ->save();
  }

  /**
   * Posts the registration webform to /_webform, as the front does.
   *
   * @return array
   *   The HTTP status and the account created for the mail, if any.
   */
  protected function postRegistration(): array {
    $url = Url::fromRoute('vactory_decoupled_webform.webform_submit', [], ['absolute' => TRUE])->toString();
    $response = \Drupal::httpClient()->post($url . '?_format=json', [
      'form_params' => [
        'webform_id' => 'vactory_espace_prive_register',
        'in_draft' => 'false',
        'field_first_name' => 'Test',
        'field_last_name' => 'Closed',
        'mail' => $this->mail,
        'pass' => $this->randomMachineName(12) . 'aA1!',
      ],
      'http_errors' => FALSE,
    ]);
    $storage = \Drupal::entityTypeManager()->getStorage('user');
    $storage->resetCache();
    $accounts = $storage->loadByProperties(['mail' => $this->mail]);
    return [
      'status' => $response->getStatusCode(),
      'body' => (string) $response->getBody(),
      'account' => $accounts ? reset($accounts) : NULL,
    ];
  }

  /**
   * Registration closed to visitors: refused, and no account is created.
   *
   * Until Redmine #71800, the account was created (blocked) anyway.
   */
  public function testAdminOnlyRefusesRegistration(): void {
    $this->setRegister(UserInterface::REGISTER_ADMINISTRATORS_ONLY);
    $result = $this->postRegistration();
    $this->assertSame(403, $result['status'], $result['body']);
    $this->assertNull($result['account']);
  }

  /**
   * Registration closed: the answer does not tell whether the mail is known.
   */
  public function testAdminOnlyDoesNotDiscloseExistingMail(): void {
    $this->setRegister(UserInterface::REGISTER_ADMINISTRATORS_ONLY);
    $existing = $this->createUser([], NULL, FALSE, ['mail' => $this->mail]);
    $result = $this->postRegistration();
    $this->assertSame(403, $result['status'], $result['body']);
    $this->assertStringNotContainsString('already in existence', $result['body']);
    $existing->delete();
  }

  /**
   * Registration open to visitors: the account is created.
   */
  public function testVisitorsCanRegister(): void {
    $this->setRegister(UserInterface::REGISTER_VISITORS);
    $result = $this->postRegistration();
    $this->assertSame(200, $result['status'], $result['body']);
    $this->assertInstanceOf(UserInterface::class, $result['account']);
  }

}
