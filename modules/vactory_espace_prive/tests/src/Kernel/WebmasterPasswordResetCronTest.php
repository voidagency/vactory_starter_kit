<?php

namespace Drupal\Tests\vactory_espace_prive\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\vactory_espace_prive\Services\EspacePriveManager;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Password given by the cron to webmasters whose password has expired.
 *
 * The password comes from the password generator of core, one per account
 * (Redmine #69089). Which accounts are reset, and when, is unchanged.
 *
 * The cron hook of the module runs as in production, with the field and the
 * settings shipped in config/install (password lifetime: 15 days).
 *
 * @group vactory_espace_prive
 */
#[RunTestsInSeparateProcesses]
class WebmasterPasswordResetCronTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'datetime',
    'vactory_espace_prive',
  ];

  /**
   * The settings have keys without schema yet (Redmine #71770).
   *
   * @var string[]
   */
  protected static $configSchemaCheckerExclusions = ['vactory_espace_prive.settings'];

  /**
   * Password of the accounts before the cron run.
   */
  protected const INITIAL_PASS = 'initial-pass';

  /**
   * Passwords given by the password generator of core, in order.
   *
   * @var \ArrayObject
   */
  protected $generated;

  /**
   * Request time of the cron run.
   *
   * @var int
   */
  protected $now;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');

    $shipped = new FileStorage($this->container->get('extension.list.module')->getPath('vactory_espace_prive') . '/config/install');
    FieldStorageConfig::create($shipped->read('field.storage.user.field_reset_password_date'))->save();
    FieldConfig::create($shipped->read('field.field.user.user.field_reset_password_date'))->save();
    $this->config('vactory_espace_prive.settings')->setData($shipped->read('vactory_espace_prive.settings'))->save();
    Role::create(['id' => 'webmaster', 'label' => 'Webmaster'])->save();

    // The generator of core, recording what it gives.
    $this->generated = new \ArrayObject();
    $this->container->set('password_generator', new class($this->container->get('password_generator'), $this->generated) implements PasswordGeneratorInterface {

      /**
       * The password generator of core.
       *
       * @var \Drupal\Core\Password\PasswordGeneratorInterface
       */
      protected $core;

      /**
       * Generated passwords.
       *
       * @var \ArrayObject
       */
      protected $generated;

      /**
       * Constructs the recording generator.
       */
      public function __construct(PasswordGeneratorInterface $core, \ArrayObject $generated) {
        $this->core = $core;
        $this->generated = $generated;
      }

      /**
       * {@inheritdoc}
       */
      public function generate(int $length = 10): string {
        $password = $this->core->generate($length);
        $this->generated[] = $password;
        return $password;
      }

    });

    $this->now = $this->container->get('datetime.time')->getRequestTime();
  }

  /**
   * An expired password is replaced by a generated one, per account.
   */
  public function testExpiredPasswordIsReplacedWithGeneratedPassword(): void {
    $this->assertSame(15, $this->config('vactory_espace_prive.settings')->get('password_lifetime'), 'Lifetime shipped by the module.');
    $accounts = [
      // Exactly the lifetime.
      $this->createAccount('webmaster_15_days', ['webmaster'], $this->now - 15 * 86400),
      // Long expired.
      $this->createAccount('webmaster_400_days', ['webmaster'], $this->now - 400 * 86400),
    ];

    $this->runCron();

    $hashes = [];
    foreach ($accounts as $account) {
      $reloaded = $this->reload($account);
      $hash = $reloaded->getPassword();
      $this->assertFalse($this->checkPassword(self::INITIAL_PASS, $hash), $account->getAccountName() . ': the expired password is replaced.');
      $this->assertSame($this->storageDate($this->now), $reloaded->get('field_reset_password_date')->value, $account->getAccountName() . ': reset date set to the cron run.');
      $hashes[$account->getAccountName()] = $hash;
    }

    $this->assertCount(2, $this->generated, 'One password generated per expired account.');
    $this->assertNotSame($this->generated[0], $this->generated[1], 'Each account gets its own password.');
    foreach ($hashes as $name => $hash) {
      $matching = array_filter($this->generated->getArrayCopy(), fn (string $password) => $this->checkPassword($password, $hash));
      $this->assertCount(1, $matching, $name . ': the new password is a generated one.');
    }
  }

  /**
   * Accounts that are not due keep their password and their date.
   */
  public function testAccountsNotDueAreUnchanged(): void {
    $recent = $this->createAccount('webmaster_recent', ['webmaster'], $this->now - 15 * 86400 + 1);
    $future = $this->createAccount('webmaster_future', ['webmaster'], $this->now + 86400);
    $editor = $this->createAccount('not_a_webmaster', [], $this->now - 400 * 86400);
    $no_date = $this->createAccount('webmaster_no_date', ['webmaster'], NULL);

    $this->runCron();

    $this->assertCount(0, $this->generated, 'No password generated.');
    foreach ([$recent, $future, $editor, $no_date] as $account) {
      $this->assertTrue($this->checkPassword(self::INITIAL_PASS, $this->reload($account)->getPassword()), $account->getAccountName() . ': password kept.');
    }
    $this->assertSame($this->storageDate($this->now - 15 * 86400 + 1), $this->reload($recent)->get('field_reset_password_date')->value);
    $this->assertSame($this->storageDate($this->now + 86400), $this->reload($future)->get('field_reset_password_date')->value);
    $this->assertSame($this->storageDate($this->now - 400 * 86400), $this->reload($editor)->get('field_reset_password_date')->value);
    // A webmaster without a date gets one; the password is kept.
    $this->assertSame($this->storageDate($this->now), $this->reload($no_date)->get('field_reset_password_date')->value);
  }

  /**
   * Without a password lifetime, the cron changes nothing.
   */
  public function testNothingChangesWithoutLifetime(): void {
    $account = $this->createAccount('webmaster_expired', ['webmaster'], $this->now - 400 * 86400);
    foreach ([0, NULL] as $lifetime) {
      $settings = $this->config('vactory_espace_prive.settings');
      if ($lifetime === NULL) {
        $settings->clear('password_lifetime');
      }
      else {
        $settings->set('password_lifetime', $lifetime);
      }
      $settings->save();

      $this->runCron();

      $reloaded = $this->reload($account);
      $this->assertTrue($this->checkPassword(self::INITIAL_PASS, $reloaded->getPassword()), var_export($lifetime, TRUE) . ': password kept.');
      $this->assertSame($this->storageDate($this->now - 400 * 86400), $reloaded->get('field_reset_password_date')->value, var_export($lifetime, TRUE) . ': date kept.');
    }
    $this->assertCount(0, $this->generated, 'No password generated.');
  }

  /**
   * The manager built with the three arguments of before 3.4.0 still works.
   *
   * As a project that extends the class, or defines the service again, would
   * build it. It takes the password generator of core, with a deprecation
   * warning, until 3.5.0.
   *
   * @group legacy
   */
  public function testManagerWithoutPasswordGenerator(): void {
    $account = $this->createAccount('webmaster_expired', ['webmaster'], $this->now - 400 * 86400);

    $this->expectDeprecation('Calling Drupal\vactory_espace_prive\Services\EspacePriveManager::__construct() without the $passwordGenerator argument is deprecated in vactory_starter_kit:3.4.0 and is removed from vactory_starter_kit:3.5.0. Pass the password_generator service. See https://github.com/voidagency/vactory_starter_kit/pull/1077');
    $this->container->set('vactory_espace_prive.manager', new EspacePriveManager(
      $this->container->get('entity_type.manager'),
      $this->container->get('config.factory'),
      $this->container->get('datetime.time'),
    ));

    $this->runCron();

    $hash = $this->reload($account)->getPassword();
    $this->assertFalse($this->checkPassword(self::INITIAL_PASS, $hash), 'The expired password is replaced.');
    $this->assertCount(1, $this->generated, 'The password comes from the password generator of core.');
    $this->assertTrue($this->checkPassword($this->generated[0], $hash), 'The new password is the generated one.');
  }

  /**
   * Creates an active account with a password and a last reset date.
   *
   * @param string $name
   *   Account name.
   * @param string[] $roles
   *   Roles of the account.
   * @param int|null $last_reset
   *   Timestamp of the last reset, or NULL for an empty date.
   */
  protected function createAccount(string $name, array $roles, ?int $last_reset): UserInterface {
    $account = User::create([
      'name' => $name,
      'mail' => $name . '@example.com',
      'pass' => self::INITIAL_PASS,
      'status' => 1,
      'roles' => $roles,
      'field_reset_password_date' => $last_reset === NULL ? NULL : $this->storageDate($last_reset),
    ]);
    $account->save();
    return $account;
  }

  /**
   * Runs the cron hook of the module, as the cron does.
   */
  protected function runCron(): void {
    $this->container->get('module_handler')->invoke('vactory_espace_prive', 'cron');
  }

  /**
   * Loads an account again from the database.
   */
  protected function reload(UserInterface $account): UserInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('user');
    $storage->resetCache([$account->id()]);
    return $storage->load($account->id());
  }

  /**
   * Whether a password matches a stored hash.
   */
  protected function checkPassword(string $password, string $hash): bool {
    return $this->container->get('password')->check($password, $hash);
  }

  /**
   * A timestamp in the storage format of the date field (UTC).
   */
  protected function storageDate(int $timestamp): string {
    return gmdate(DateTimeItemInterface::DATETIME_STORAGE_FORMAT, $timestamp);
  }

}
