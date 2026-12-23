<?php

namespace Drupal\Tests\vactory_quiz_certificat\Kernel;

use Drupal\Component\Render\MarkupInterface;
use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Logger\RfcLoggerTrait;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\symfony_mailer\LegacyMailerHelper;
use Drupal\symfony_mailer\MailerHelperInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Notification mail of the certificate (Redmine #71473).
 *
 * Until 3.4.1: the queue, run by Drush without --uri, built the links of the
 * mail without the domain of the site ("http:///system/files/..."); the body
 * was a string, escaped by symfony_mailer; a mail that could not be sent was
 * lost, the item being done once the PDF was written.
 *
 * @group vactory_quiz_certificat
 */
#[RunTestsInSeparateProcesses]
class CertificatNotificationMailTest extends KernelTestBase implements LoggerInterface {

  use AssertMailTrait;
  use RfcLoggerTrait;
  use UserCreationTrait;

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
    'system_mail_failure_test',
    'vactory_html2pdf',
    'vactory_quiz',
    'vactory_quiz_history',
    'vactory_quiz_certificat',
  ];

  /**
   * Name of the queue.
   */
  protected const QUEUE = 'quiz_certificat_queue_processor';

  /**
   * Messages logged in the channel of the module.
   *
   * @var string[]
   */
  protected array $logged = [];

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container) {
    parent::register($container);
    $container->register('stream_wrapper.private', PrivateStream::class)
      ->addTag('stream_wrapper', ['scheme' => 'private']);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFilesystem() {
    parent::setUpFilesystem();
    mkdir($this->siteDirectory . '/private', 0775);
    $this->setSetting('file_private_path', $this->siteDirectory . '/private');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The modules live in the profile: their config schema is only discovered
    // when the profile is the install profile.
    $this->setInstallProfile('vactory_starter_kit');
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('vactory_quiz_history', ['vactory_quiz_history']);
    $this->installConfig(['filter', 'vactory_html2pdf']);
    // The shipped settings only: the module also ships fields of the quiz.
    $shipped = new FileStorage($this->container->get('extension.list.module')->getPath('vactory_quiz_certificat') . '/config/install');
    $this->config('vactory_quiz_certificat.settings')
      ->setData($shipped->read('vactory_quiz_certificat.settings'))
      ->set('enable_email', TRUE)
      ->save();
    $this->container->get('logger.factory')->addLogger($this);
    // The first account is the super user: not used.
    $this->createUser();
  }

  /**
   * {@inheritdoc}
   */
  public function log($level, string|\Stringable $message, array $context = []): void {
    if (($context['channel'] ?? '') === 'vactory_quiz_certificat') {
      $this->logged[] = strtr((string) $message, array_filter($context, 'is_scalar'));
    }
  }

  /**
   * Uses the given mail backend.
   */
  protected function useMailBackend(string $plugin_id): void {
    $GLOBALS['config']['system.mail']['interface']['default'] = $plugin_id;
    $this->container->get('config.factory')->reset('system.mail');
  }

  /**
   * Queues a certificate request, as the quiz form does.
   */
  protected function queueRequest(UserInterface $user): void {
    $quiz = Node::create(['type' => 'page', 'title' => 'Quiz']);
    $quiz->save();
    $this->container->get('queue')->get(self::QUEUE)->createItem([
      'html_output' => '<h1>Certificat</h1>',
      'output_file' => 'private://quiz_certificat/2026-12/c.pdf',
      'quiz_id' => $quiz->id(),
      'user_id' => $user->id(),
      'user_mark' => 10,
      'user_answers' => '[]',
      'certificat_url' => 'https://site.example/system/files/quiz_certificat/2026-12/c.pdf',
      'quiz_url' => 'https://site.example/fr/quiz',
    ]);
  }

  /**
   * Releases the items whose delay is over, as system_cron() does.
   */
  protected function expireDelays(): void {
    $this->container->get('database')->update('queue')
      ->fields(['expire' => 1])
      ->condition('name', self::QUEUE)
      ->execute();
    $this->container->get('queue')->get(self::QUEUE)->garbageCollection();
  }

  /**
   * The links of the mail are those built during the request of the user.
   */
  public function testLinksComeFromTheRequest(): void {
    $this->queueRequest($this->createUser([], 'jane'));
    $this->container->get('cron')->run();

    $mails = $this->getMails(['id' => 'vactory_quiz_certificat_quiz_certificate_mail']);
    $this->assertCount(1, $mails);
    $this->assertStringContainsString('https://site.example/system/files/quiz_certificat/2026-12/c.pdf', (string) $mails[0]['body']);
    $this->assertStringContainsString('https://site.example/fr/quiz', (string) $mails[0]['body']);
  }

  /**
   * The body is markup: a mailer that sends HTML does not escape it.
   */
  public function testBodyIsHtml(): void {
    $message = ['body' => []];
    vactory_quiz_certificat_mail('quiz_certificate_mail', $message, ['tokens' => ['quiz_user_first_name' => '<b>Jane</b>']]);
    $this->assertInstanceOf(MarkupInterface::class, $message['body'][0]);

    // Body as symfony_mailer builds it from a legacy message.
    $helper = new LegacyMailerHelper($this->createMock(MailerHelperInterface::class));
    $build = $helper->formatBody($message['body']);
    $html = (string) $this->container->get('renderer')->renderInIsolation($build);
    $this->assertStringContainsString('<p>Hello', $html);
    $this->assertStringNotContainsString('&lt;p&gt;', $html);
    // A token value stays escaped.
    $this->assertStringContainsString('&lt;b&gt;Jane&lt;/b&gt;', $html);
  }

  /**
   * A mail that cannot be sent is retried later, without a new PDF.
   */
  public function testFailedMailIsRetried(): void {
    $this->useMailBackend('test_php_mail_failure');
    $this->queueRequest($this->createUser([], 'jane'));
    $queue = $this->container->get('queue')->get(self::QUEUE);

    $this->container->get('cron')->run();
    $this->assertFileExists('private://quiz_certificat/2026-12/c.pdf');
    $this->assertSame(1, (int) $queue->numberOfItems(), 'The notification waits in the queue.');
    unlink('private://quiz_certificat/2026-12/c.pdf');

    $this->useMailBackend('test_mail_collector');
    $this->expireDelays();
    $this->container->get('cron')->run();

    $this->assertCount(1, $this->getMails(['id' => 'vactory_quiz_certificat_quiz_certificate_mail']));
    $this->assertSame(0, (int) $queue->numberOfItems());
    $this->assertFileDoesNotExist('private://quiz_certificat/2026-12/c.pdf', 'The PDF is not generated again.');
  }

  /**
   * After a day of failures, the notification is given up and logged.
   */
  public function testFailedMailIsGivenUp(): void {
    $this->useMailBackend('test_php_mail_failure');
    $user = $this->createUser([], 'jane');
    $quiz = Node::create(['type' => 'page', 'title' => 'Quiz']);
    $quiz->save();
    $queue = $this->container->get('queue')->get(self::QUEUE);
    $queue->createItem([
      'mail_only' => TRUE,
      'certificat_uri' => 'private://quiz_certificat/2026-12/c.pdf',
      'quiz_id' => $quiz->id(),
      'user_id' => $user->id(),
      'mail_since' => $this->container->get('datetime.time')->getRequestTime() - 2 * 86400,
    ]);

    $this->container->get('cron')->run();
    $this->assertSame(0, (int) $queue->numberOfItems());
    $this->assertStringContainsString('given up', end($this->logged));
  }

}
