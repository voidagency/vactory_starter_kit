<?php

namespace Drupal\Tests\vactory_quiz_certificat\Kernel;

use Drupal\Core\Config\FileStorage;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\Core\Test\AssertMailTrait;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Certificate and notification mail on a site without the name fields.
 *
 * The first and last name fields of the account come with vactory_user, which
 * this module does not require. Until 3.4.1 they were read without checking
 * them: "Field field_first_name is unknown" when the certificate was asked
 * for, and in the queue worker after the PDF was written, so the item was
 * processed again on each cron run (Redmine #71442).
 *
 * @group vactory_quiz_certificat
 */
#[RunTestsInSeparateProcesses]
class CertificatWithoutNameFieldsTest extends KernelTestBase {

  use AssertMailTrait;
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
    $this->installConfig(['vactory_html2pdf']);
    // The shipped settings only: the module also ships fields of the quiz.
    $shipped = new FileStorage($this->container->get('extension.list.module')->getPath('vactory_quiz_certificat') . '/config/install');
    $this->config('vactory_quiz_certificat.settings')->setData($shipped->read('vactory_quiz_certificat.settings'))->save();
    // The first account is the super user: not used.
    $this->createUser();
  }

  /**
   * A quiz (any content type: the worker only needs a node).
   */
  protected function quiz(): Node {
    $quiz = Node::create(['type' => 'page', 'title' => 'Quiz without names']);
    $quiz->save();
    return $quiz;
  }

  /**
   * The certificate is built: its file name has no name part.
   */
  public function testCertificatInfos(): void {
    $user = $this->createUser([], 'jane');
    $this->setCurrentUser($user);
    $infos = $this->container->get('vactory_quiz_certificat.manager')->getCertificatInfos($this->quiz()->id());
    $this->assertMatchesRegularExpression('@^private://quiz_certificat/\d{4}-\d{2}/Certif-\d+-' . $user->id() . '-[0-9a-f]{16}\.pdf$@', $infos['output_file']);
    // The shipped certificate names the user, without raw tokens.
    $this->assertStringContainsString('<h2 class="name">jane </h2>', $infos['html_output']);
    $this->assertStringNotContainsString('[current-user:', $infos['html_output']);
    $this->assertStringNotContainsString('[quiz:', $infos['html_output']);
  }

  /**
   * The name tokens are escaped, as any token value without markup.
   */
  public function testNameTokensAreEscaped(): void {
    $html = $this->container->get('token')->replace('<h2>[quiz:user_first_name] [quiz:user_last_name]</h2>', [
      'quiz_user_first_name' => '<img src="https://example.com/x.png">',
      'quiz_user_last_name' => 'Doe & <b>Co</b>',
    ]);
    $this->assertSame('<h2>&lt;img src=&quot;https://example.com/x.png&quot;&gt; Doe &amp; &lt;b&gt;Co&lt;/b&gt;</h2>', $html);
  }

  /**
   * The cron writes the PDF and sends the mail, with the account name.
   */
  public function testQueueSendsTheMail(): void {
    $this->config('vactory_quiz_certificat.settings')->set('enable_email', 1)->save();
    $user = $this->createUser([], 'jane');
    $quiz = $this->quiz();
    $queue = $this->container->get('queue')->get(self::QUEUE);
    $queue->createItem([
      'html_output' => '<h1>Certificat</h1>',
      'output_file' => 'private://quiz_certificat/2026-12/c.pdf',
      'quiz_id' => $quiz->id(),
      'user_id' => $user->id(),
      'user_mark' => 10,
      'user_answers' => '[]',
    ]);

    $this->container->get('cron')->run();

    $this->assertSame(0, (int) $queue->numberOfItems(), 'The item is processed once.');
    $this->assertFileExists('private://quiz_certificat/2026-12/c.pdf');
    $mails = $this->getMails(['id' => 'vactory_quiz_certificat_quiz_certificate_mail']);
    $this->assertCount(1, $mails);
    $this->assertSame($user->getEmail(), $mails[0]['to']);
    $this->assertMatchesRegularExpression('/^Hello\s+jane,/u', (string) $mails[0]['body']);
  }

}
