<?php

namespace Drupal\Tests\vactory_two_factors_auth\Kernel;

use Behat\Mink\Driver\BrowserKitDriver;
use Behat\Mink\Driver\DriverInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\HttpKernelUiHelperTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\RoleInterface;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\HttpKernelBrowser;

/**
 * The second factor form, through the HTTP kernel as a browser uses it.
 *
 * Password login, code sent to the account, code entered.
 *
 * @group vactory_two_factors_auth
 */
#[RunTestsInSeparateProcesses]
class TwoFactorsOtpFormTest extends KernelTestBase {

  use AssertMailTrait;
  use HttpKernelUiHelperTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'text',
    'filter',
    'node',
    'vactory_sms_sender',
    'vactory_otp',
    'vactory_espace_prive',
    'vactory_two_factors_auth',
  ];

  /**
   * The settings of vactory_espace_prive have no schema yet.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * An account with the second factor.
   */
  protected UserInterface $account;

  /**
   * A second account with the second factor.
   */
  protected UserInterface $otherAccount;

  /**
   * Passwords of the accounts, generated for each test, keyed by name.
   *
   * @var string[]
   */
  protected array $passwords = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installConfig(['system', 'user']);
    $this->config('vactory_espace_prive.settings')
      ->set('path_login', '/espace-prive/login')
      ->set('path_register', '/espace-prive/register')
      ->set('path_profile', '/espace-prive/profile')
      ->set('path_welcome', '/espace-prive/welcome')
      ->set('path_password', '/espace-prive/password')
      ->save();
    $this->config('system.mail')->set('interface.default', 'test_mail_collector')->save();
    $this->config('system.site')->set('mail', 'site@example.com')->save();
    FieldStorageConfig::create([
      'field_name' => 'field_telephone',
      'entity_type' => 'user',
      'type' => 'string',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_telephone',
      'entity_type' => 'user',
      'bundle' => 'user',
    ])->save();
    Role::load(RoleInterface::ANONYMOUS_ID)->grantPermission('access content')->save();
    // The admin account (uid 1) is kept out of the way.
    User::create(['name' => 'admin', 'mail' => 'admin@example.com', 'status' => 1])->save();
    $this->passwords = [
      'account' => $this->randomMachineName(32),
      'other' => $this->randomMachineName(32),
    ];
    $this->account = User::create([
      'name' => 'account',
      'mail' => 'account@example.com',
      'pass' => $this->passwords['account'],
      'status' => 1,
    ]);
    $this->account->save();
    $this->otherAccount = User::create([
      'name' => 'other',
      'mail' => 'other@example.com',
      'pass' => $this->passwords['other'],
      'status' => 1,
    ]);
    $this->otherAccount->save();
    $this->container->get('router.builder')->rebuild();
    $this->getSession()->getDriver()->getClient()->followRedirects(FALSE);
  }

  /**
   * The browser session, kept across requests as a session cookie would.
   */
  protected SessionInterface $browserSession;

  /**
   * {@inheritdoc}
   */
  protected function getDefaultDriverInstance(): DriverInterface {
    $this->browserSession = new Session(new MockArraySessionStorage());
    // Same object as the session service, as for a web request.
    $this->container->set('session', $this->browserSession);
    $client = new class($this->container->get('http_kernel'), $this->browserSession) extends HttpKernelBrowser {

      /**
       * Keeps one session for all requests.
       */
      public function __construct($kernel, protected SessionInterface $browserSession) {
        parent::__construct($kernel);
      }

      /**
       * {@inheritdoc}
       */
      protected function filterRequest($request): Request {
        $request = parent::filterRequest($request);
        $request->setSession($this->browserSession);
        // Each web request is a new PHP process: no form error left from the
        // previous one, and the user comes from the session cookie.
        (new \ReflectionProperty(FormState::class, 'anyErrors'))->setValue(NULL, FALSE);
        $uid = $this->browserSession->get('uid');
        \Drupal::currentUser()->setAccount($uid ? User::load($uid) : new AnonymousUserSession());
        return $request;
      }

    };
    return new BrowserKitDriver($client);
  }

  /**
   * Posts the form shown on the current page back to $path.
   *
   * A browser posts to the page address (the kernel test renders action="/").
   */
  protected function post(string $path, array $fields, string $op): void {
    $build_id = $this->getSession()->getPage()->find('css', 'input[name="form_build_id"]')->getValue();
    $this->getSession()->getDriver()->getClient()->request('POST', $path, $fields + [
      'form_build_id' => $build_id,
      'form_id' => 'vactory_two_factors_auth',
      'op' => $op,
    ]);
  }

  /**
   * Asks the form to send a code to the account's email.
   */
  protected function requestCode(string $path): void {
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(200);
    $this->post($path, ['otp_method' => 'email'], 'Envoyer le code');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->fieldExists('otp_code');
  }

  /**
   * The uid of the session opened by the last request.
   */
  protected function sessionUid(): int {
    return (int) $this->browserSession->get('uid');
  }

  /**
   * Logs in with the password, through the login form.
   *
   * @return string
   *   The second factor form address the browser is sent to.
   */
  protected function passwordLogin(string $name): string {
    $this->drupalGet('/espace-prive/login');
    $build_id = $this->getSession()->getPage()->find('css', 'input[name="form_build_id"]')->getValue();
    // The module sends its redirect itself, before the login form's own.
    ob_start();
    $this->getSession()->getDriver()->getClient()->request('POST', '/espace-prive/login', [
      'name' => $name,
      'pass' => $this->passwords[$name],
      'form_build_id' => $build_id,
      'form_id' => 'user_login_form',
      'op' => 'Log in',
    ]);
    $sent = ob_get_clean();
    $this->assertSame(0, $this->sessionUid(), 'No session after the password alone.');
    $this->assertSame(1, preg_match('#(/espace-prive/verify-user/[0-9a-f]+)#', $sent, $m), 'Redirected to the second factor form.');
    return $m[1];
  }

  /**
   * The code of the last mail sent.
   */
  protected function lastMailedCode(string $to): string {
    $mails = $this->getMails();
    $mail = end($mails);
    $this->assertSame($to, $mail['to']);
    $this->assertSame(1, preg_match('/\b(\d{4,6})\b/', strip_tags((string) $mail['body']), $m));
    return $m[1];
  }

  /**
   * Submits a code on the current form.
   */
  protected function enterCode(string $path, string $code): void {
    $this->post($path, ['otp_code' => $code], 'Terminer');
  }

  /**
   * An address not issued by the login in progress opens no form.
   */
  public function testUnknownAddressIsNotFound(): void {
    $paths = [
      '1',
      (string) $this->account->id(),
      'abc',
      str_repeat('a', 43),
      bin2hex(random_bytes(32)),
    ];
    foreach ($paths as $path) {
      $this->drupalGet('/espace-prive/verify-user/' . $path);
      $this->assertSession()->statusCodeEquals(404);
    }
    // With a login in progress, only its own address opens the form.
    $own_path = $this->passwordLogin('account');
    foreach ($paths as $path) {
      $this->drupalGet('/espace-prive/verify-user/' . $path);
      $this->assertSession()->statusCodeEquals(404);
    }
    $this->drupalGet($own_path);
    $this->assertSession()->statusCodeEquals(200);
  }

  /**
   * The address of a login opens the form only in the session of that login.
   */
  public function testAddressIsTiedToItsLogin(): void {
    $first_path = $this->passwordLogin('account');
    // Another browser: a new session, then a login with a second account.
    $this->browserSession->clear();
    $own_path = $this->passwordLogin('other');
    $this->assertNotSame($first_path, $own_path);
    $this->drupalGet($first_path);
    $this->assertSession()->statusCodeEquals(404);

    $this->requestCode($own_path);
    $this->enterCode($own_path, $this->lastMailedCode('other@example.com'));
    $this->assertSame(303, $this->getSession()->getStatusCode());
    $this->assertSame((int) $this->otherAccount->id(), $this->sessionUid());
  }

  /**
   * Password, then the mailed six digit code, opens the session once.
   */
  public function testPasswordThenCodeOpensSession(): void {
    $path = $this->passwordLogin('account');
    // The address carries a random token of the login.
    $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', basename($path));
    $this->requestCode($path);
    $code = $this->lastMailedCode('account@example.com');
    $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    $this->enterCode($path, $code);
    $this->assertSame(303, $this->getSession()->getStatusCode());
    $this->assertSame((int) $this->account->id(), $this->sessionUid());
  }

  /**
   * After too many wrong codes, the right code no longer works.
   */
  public function testWrongCodesEndTheLogin(): void {
    $path = $this->passwordLogin('account');
    $this->requestCode($path);
    $code = $this->lastMailedCode('account@example.com');
    $wrong = $code === '999999' ? '999998' : '999999';
    for ($i = 0; $i < 5; $i++) {
      $this->enterCode($path, $wrong);
      $this->assertSame(200, $this->getSession()->getStatusCode());
      $this->assertSame(0, $this->sessionUid());
    }
    $this->enterCode($path, $code);
    $this->assertNotSame(303, $this->getSession()->getStatusCode());
    $this->assertSame(0, $this->sessionUid(), 'Login ended after too many wrong codes.');
    // The password is asked again.
    $this->drupalGet($path);
    $this->assertSession()->statusCodeEquals(404);
  }

  /**
   * Wrong codes count per account, across logins.
   */
  public function testWrongCodesAreFloodControlled(): void {
    for ($login = 0; $login < 2; $login++) {
      $path = $this->passwordLogin('account');
      $this->requestCode($path);
      $code = $this->lastMailedCode('account@example.com');
      $wrong = $code === '999999' ? '999998' : '999999';
      for ($i = 0; $i < 5; $i++) {
        $this->enterCode($path, $wrong);
      }
    }
    $path = $this->passwordLogin('account');
    $this->requestCode($path);
    $this->enterCode($path, $this->lastMailedCode('account@example.com'));
    $this->assertSame(0, $this->sessionUid(), 'Blocked by flood control.');
    $this->assertSession()->pageTextContains('Trop de tentatives');
  }

  /**
   * An expired code does not open the session.
   */
  public function testExpiredCodeIsRejected(): void {
    $path = $this->passwordLogin('account');
    $this->requestCode($path);
    $code = $this->lastMailedCode('account@example.com');
    $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    // Age the code past its lifetime (300 s by default).
    $pending = $this->browserSession->get('vactory_two_factors_auth');
    $pending['otp_created'] -= 301;
    $this->browserSession->set('vactory_two_factors_auth', $pending);
    $this->enterCode($path, $code);
    $this->assertSame(0, $this->sessionUid());
    $this->assertSession()->pageTextContains("n'est plus valide");
  }

}
