<?php

namespace Drupal\vactory_quiz_certificat\Plugin\QueueWorker;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Mail\MailManagerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\DelayedRequeueException;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Drupal\vactory_html2pdf\Services\VactoryHtml2PdfException;
use Drupal\vactory_html2pdf\Services\VactoryHtml2PdfManager;
use Drupal\vactory_quiz\Services\VactoryQuizManager;
use Mpdf\MpdfException;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Quiz certificat queue worker processor.
 *
 * @QueueWorker(
 *   id = "quiz_certificat_queue_processor",
 *   title = @Translation("Quiz Certificat Queue Worker"),
 *   cron = {"time" = 60}
 * )
 */
class GenerateCertificatQueueProcessor extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  /**
   * Vactory Html to PDF service.
   *
   * @var \Drupal\vactory_html2pdf\Services\VactoryHtml2PdfManager
   */
  protected $html2PdfManager;

  /**
   * Quiz manager service.
   *
   * @var \Drupal\vactory_quiz\Services\VactoryQuizManager
   */
  protected $quizManager;

  /**
   * Vactory Html to PDF service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Mail manager service.
   *
   * @var \Drupal\Core\Mail\MailManagerInterface
   */
  protected $mailManager;

  /**
   * Language manager service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ImmutableConfig
   */
  protected $quizCertificatConfig;

  /**
   * Default language ID.
   *
   * @var string
   */
  protected $defaultLangcode;

  /**
   * Default language ID.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * {@inheritDoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    $plugin_definition,
    VactoryHtml2PdfManager $html2PdfManager,
    VactoryQuizManager $quizManager,
    EntityTypeManagerInterface $entityTypeManager,
    MailManagerInterface $mailManager,
    LanguageManagerInterface $languageManager,
    ConfigFactoryInterface $configFactory,
    EntityRepositoryInterface $entityRepository,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->html2PdfManager = $html2PdfManager;
    $this->quizManager = $quizManager;
    $this->entityTypeManager = $entityTypeManager;
    $this->mailManager = $mailManager;
    $this->languageManager = $languageManager;
    $this->configFactory = $configFactory;
    $this->defaultLangcode = $this->languageManager->getDefaultLanguage()->getId();
    $this->quizCertificatConfig = $this->configFactory->get('vactory_quiz_certificat.settings');
    $this->entityRepository = $entityRepository;
  }

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('vactory_html2pdf.manager'),
      $container->get('vactory_quiz.manager'),
      $container->get('entity_type.manager'),
      $container->get('plugin.manager.mail'),
      $container->get('language_manager'),
      $container->get('config.factory'),
      $container->get('entity.repository')
    );
  }

  /**
   * Seconds before an item that could not be processed is claimed again.
   *
   * Same value as the "cron" time of the worker, which was the lease of a
   * failed item: such an item is retried by a following cron run.
   */
  protected const RETRY_DELAY = 60;

  /**
   * Seconds before a notification mail that could not be sent is retried.
   */
  protected const MAIL_RETRY_DELAY = 900;

  /**
   * Seconds during which a notification mail is retried, then given up.
   */
  protected const MAIL_RETRY_PERIOD = 86400;

  /**
   * Logs why an item is not processed and builds the exception to throw.
   *
   * The item stays in the queue and is claimed again after the delay, the
   * other items of the queue are still processed. Core does not log this
   * exception: the reason is logged here.
   *
   * @param string $reason
   *   Why the certificate could not be generated.
   *
   * @return \Drupal\Core\Queue\DelayedRequeueException
   *   The exception to throw from processItem().
   */
  protected function retryLater(string $reason): DelayedRequeueException {
    $message = 'Certificate not generated, item kept in the queue and retried later: ' . $reason;
    \Drupal::logger('vactory_quiz_certificat')->error('Certificate not generated, item kept in the queue and retried later: @reason', [
      '@reason' => $reason,
    ]);
    return new DelayedRequeueException(static::RETRY_DELAY, $message);
  }

  /**
   * Logs why an item is dropped: it can never be processed.
   *
   * Missing or invalid data, deleted user or quiz: retrying would fail the
   * same way on each cron run. processItem() returns after this call, and the
   * cron removes the item from the queue.
   *
   * @param string $reason
   *   Why the certificate cannot be generated.
   */
  protected function drop(string $reason): void {
    \Drupal::logger('vactory_quiz_certificat')->error('Certificate not generated, item removed from the queue: @reason', [
      '@reason' => $reason,
    ]);
  }

  /**
   * Returns why the item data cannot be processed, or NULL.
   */
  protected function invalidDataReason($data): ?string {
    $reason = NULL;
    $required = [
      'html_output',
      'output_file',
      'quiz_id',
      'user_id',
      'user_answers',
      'user_mark',
    ];
    if (is_array($data) && !empty($data['mail_only'])) {
      // Notification of a certificate already generated.
      $required = ['certificat_uri', 'quiz_id', 'user_id', 'mail_since'];
    }
    if (!is_array($data) || array_diff($required, array_keys(array_filter($data, static fn($value) => $value !== NULL)))) {
      $reason = 'Insufficient item data missing one of ' . implode('|', $required);
    }
    elseif (!is_numeric($data['quiz_id']) || !is_numeric($data['user_id'])) {
      $reason = 'Invalid type for user_id|quiz_id data, needs to be numeric';
    }
    return $reason;
  }

  /**
   * {@inheritdoc}
   *
   * @throws \Drupal\Core\Queue\DelayedRequeueException
   *   When the PDF could not be generated: the item is retried later.
   */
  public function processItem($data) {
    $reason = $this->invalidDataReason($data);
    $user = $quiz = NULL;
    if ($reason === NULL) {
      $user = $this->entityTypeManager->getStorage('user')->load($data['user_id']);
      $quiz = $this->entityTypeManager->getStorage('node')->load($data['quiz_id']);
      if (!$user instanceof UserInterface) {
        $reason = 'No user has been found for user_id=' . $data['user_id'];
      }
      elseif (!$quiz instanceof NodeInterface) {
        $reason = 'No quiz node has been found for quiz_id=' . $data['quiz_id'];
      }
    }
    if ($reason !== NULL) {
      $this->drop($reason);
      return;
    }
    if (!empty($data['mail_only'])) {
      $this->retryNotification($user, $quiz, $data);
      return;
    }
    $html_output = $data['html_output'];
    $output_file = $data['output_file'];
    $mpdf_options = $data['mpdf_options'] ?? [];
    try {
      $file_infos = $this->html2PdfManager->html2Pdf($html_output, $output_file, $mpdf_options);
      if ($file_infos && is_array($file_infos)) {
        if (isset($file_infos['uri'])) {
          // Update user quiz history.
          $this->quizManager->updateUserAttemptHistory(
            $data['user_id'],
            $data['quiz_id'],
            $data['user_mark'],
            $data['user_answers'],
            $file_infos['uri']
          );

          // The PDF and the history are written: the item is done. A mail
          // that could not be sent gets its own item, retried later; until
          // 3.4.1 it was lost (Redmine #71473).
          if (!$this->sendNotification($user, $quiz, $file_infos['uri'], $data)) {
            \Drupal::service('queue')->get($this->getPluginId())->createItem([
              'mail_only' => TRUE,
              'certificat_uri' => $file_infos['uri'],
              'certificat_url' => $data['certificat_url'] ?? NULL,
              'quiz_url' => $data['quiz_url'] ?? NULL,
              'quiz_id' => $data['quiz_id'],
              'user_id' => $data['user_id'],
              'mail_since' => \Drupal::time()->getRequestTime(),
            ]);
            \Drupal::logger('vactory_quiz_certificat')->warning('Certificate notification not sent to user @uid, retried later.', ['@uid' => $user->id()]);
          }
        }
      }
    }
    catch (MpdfException $e) {
      throw $this->retryLater($e->getMessage());
    }
    catch (VactoryHtml2PdfException $e) {
      throw $this->retryLater($e->getMessage());
    }
  }

  /**
   * Sends the notification mail of a certificate, if enabled.
   *
   * The links come from the item, built during the request of the user. For
   * items queued before 3.4.2, they are built here; by Drush without --uri,
   * hook_mail() then takes the domain from $settings['site_domain'].
   *
   * @return bool
   *   FALSE if the mail is enabled and could not be sent.
   */
  protected function sendNotification(UserInterface $user, NodeInterface $quiz, string $uri, array $data): bool {
    if (!$this->quizCertificatConfig->get('enable_email')) {
      return TRUE;
    }
    $language = $this->languageManager->getCurrentLanguage();
    $translated_quiz = $this->entityRepository->getTranslationFromContext($quiz, $language->getId());
    $file_url = $data['certificat_url'] ?? Url::fromUri(\Drupal::service('file_url_generator')->generateAbsoluteString($uri), ['absolute' => TRUE])->toString();
    $quiz_url = $data['quiz_url'] ?? Url::fromRoute('entity.node.canonical', ['node' => $quiz->id()], [
      'absolute' => TRUE,
      'language' => $language,
    ])->toString();
    $params = [
      'tokens' => [
        'quiz_node_url' => $quiz_url,
        // The name fields come with vactory_user, which this module does not
        // require: without them, the display name.
        'quiz_user_first_name' => $user->hasField('field_first_name') ? $user->get('field_first_name')->value : $user->getDisplayName(),
        'quiz_user_last_name' => $user->hasField('field_last_name') ? $user->get('field_last_name')->value : '',
        'quiz_certificat_url' => $file_url,
        'quiz_title' => $translated_quiz->label(),
      ],
    ];
    try {
      $result = $this->mailManager->mail('vactory_quiz_certificat', 'quiz_certificate_mail', $user->getEmail(), $this->defaultLangcode, $params, NULL, TRUE);
    }
    catch (\Exception $e) {
      // A mail transport may throw instead of returning a failure.
      \Drupal::logger('vactory_quiz_certificat')->error('Certificate notification to user @uid failed: @message', [
        '@uid' => $user->id(),
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
    return !empty($result['result']);
  }

  /**
   * Sends again the notification of a certificate already generated.
   *
   * @throws \Drupal\Core\Queue\DelayedRequeueException
   *   When the mail could not be sent, during MAIL_RETRY_PERIOD.
   */
  protected function retryNotification(UserInterface $user, NodeInterface $quiz, array $data): void {
    if ($this->sendNotification($user, $quiz, $data['certificat_uri'], $data)) {
      return;
    }
    if (\Drupal::time()->getRequestTime() - (int) $data['mail_since'] < static::MAIL_RETRY_PERIOD) {
      $reason = 'Certificate notification not sent to user ' . $user->id() . ', retried later.';
      \Drupal::logger('vactory_quiz_certificat')->warning($reason);
      throw new DelayedRequeueException(static::MAIL_RETRY_DELAY, $reason);
    }
    \Drupal::logger('vactory_quiz_certificat')->error('Certificate notification not sent to user @uid since @since, given up and removed from the queue. The certificate is in the quiz history of the user.', [
      '@uid' => $user->id(),
      '@since' => date('c', (int) $data['mail_since']),
    ]);
  }

}
