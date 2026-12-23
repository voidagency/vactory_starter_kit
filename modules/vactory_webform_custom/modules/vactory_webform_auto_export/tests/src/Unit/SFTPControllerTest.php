<?php

namespace Drupal\Tests\vactory_webform_auto_export\Unit;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_webform_auto_export\Controller\SFTPController;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\AbstractLogger;
use phpseclib3\Net\SFTP;

/**
 * SFTP send of the webform exports, with phpseclib 3 or without phpseclib.
 *
 * Until 3.4.1 the send used the phpseclib 2 API only, which the profile does
 * not provide: with phpseclib 3 or without phpseclib, the cron failed with a
 * fatal error, and a failed login stopped it with exit() (Redmine #71572).
 *
 * The SFTP server is a test double of phpseclib3\Net\SFTP, defined by the
 * test when phpseclib 3 is not installed.
 *
 * @group vactory_webform_auto_export
 */
#[RunTestsInSeparateProcesses]
class SFTPControllerTest extends UnitTestCase {

  /**
   * Messages logged.
   *
   * @var string[]
   */
  private array $logged = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $logger = new class($this->logged) extends AbstractLogger {

      /**
       * Keeps a reference to the messages of the test.
       */
      public function __construct(private array &$logged) {}

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        $this->logged[] = "$level: " . strtr((string) $message, $context);
      }

    };
    $factory = $this->createMock(LoggerChannelFactoryInterface::class);
    $factory->method('get')->willReturn($logger);
    $container = new ContainerBuilder();
    $container->set('logger.factory', $factory);
    \Drupal::setContainer($container);
  }

  /**
   * Connection details of the export.
   */
  private function details(string $destination = '/upload'): array {
    return [
      'host' => 'sftp.example.com',
      'username' => 'export',
      'password' => 'secret',
      'destination' => $destination,
    ];
  }

  /**
   * Defines the phpseclib 3 test double, unless phpseclib 3 is installed.
   */
  private function definePhpseclib3Double(): void {
    if (class_exists('phpseclib3\Net\SFTP')) {
      $this->markTestSkipped('phpseclib 3 is installed: the test double cannot be defined.');
    }
    require_once dirname(__DIR__, 2) . '/fixtures/phpseclib3/SFTP.php';
  }

  /**
   * Without phpseclib, the send fails and is logged, without a fatal error.
   */
  public function testWithoutPhpseclib(): void {
    if (class_exists('phpseclib3\Net\SFTP') || class_exists('phpseclib\Net\SFTP')) {
      $this->markTestSkipped('phpseclib is installed.');
    }
    $this->assertFalse(SFTPController::send_file($this->details(), '/tmp/export.csv', 'export.csv'));
    $this->assertSame(['error: SFTP export not sent: phpseclib is not installed (composer require phpseclib/phpseclib:^3.0).'], $this->logged);
  }

  /**
   * With phpseclib 3, the file is put in the destination directory.
   */
  public function testPhpseclib3(): void {
    $this->definePhpseclib3Double();
    $this->assertTrue(SFTPController::send_file($this->details('/upload/'), '/tmp/export.csv', 'export.csv'));
    $this->assertSame([
      ['connect', 'sftp.example.com'],
      ['login', 'export'],
      ['put', '/upload/export.csv', '/tmp/export.csv', 1],
    ], SFTP::$calls);
    $this->assertSame([], $this->logged);
  }

  /**
   * The remote path, for the destinations of the settings.
   */
  public function testRemotePath(): void {
    $this->definePhpseclib3Double();
    $cases = [
      '/upload' => '/upload/export.csv',
      'upload\\' => 'upload/export.csv',
      '/' => '/export.csv',
      '' => 'export.csv',
    ];
    foreach ($cases as $destination => $expected) {
      SFTP::$calls = [];
      $this->assertTrue(SFTPController::send_file($this->details((string) $destination), '/tmp/export.csv', 'export.csv'));
      $this->assertSame($expected, SFTP::$calls[2][1], "Destination \"$destination\"");
    }
  }

  /**
   * A failed login is logged and returns FALSE; the cron goes on.
   */
  public function testLoginFailure(): void {
    $this->definePhpseclib3Double();
    $details = ['password' => 'wrong'] + $this->details();
    $this->assertFalse(SFTPController::send_file($details, '/tmp/export.csv', 'export.csv'));
    $this->assertSame(['error: SFTP export not sent: login failed on sftp.example.com.'], $this->logged);
    $this->assertNotContains('put', array_column(SFTP::$calls, 0));
  }

}
