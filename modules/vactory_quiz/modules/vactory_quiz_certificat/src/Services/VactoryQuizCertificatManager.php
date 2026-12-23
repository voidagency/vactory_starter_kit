<?php

namespace Drupal\vactory_quiz_certificat\Services;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityRepositoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Utility\Token;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;
use Drupal\vactory_quiz_certificat\Services\Exceptions\InvalidArgumentException;

/**
 * Vactory quiz manager service class.
 */
class VactoryQuizCertificatManager {

  /**
   * Entity type manager service.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Current user service.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected $currentUser;

  /**
   * Token service.
   *
   * @var \Drupal\Core\Utility\Token
   */
  protected $token;

  /**
   * State service.
   *
   * @var \Drupal\Core\State\StateInterface
   */
  protected $state;

  /**
   * The language manager service.
   *
   * @var \Drupal\Core\Language\LanguageManagerInterface
   */
  protected $languageManager;

  /**
   * The entity repository service.
   *
   * @var \Drupal\Core\Entity\EntityRepositoryInterface
   */
  protected $entityRepository;

  /**
   * {@inheritDoc}
   */
  public function __construct(
    EntityTypeManagerInterface $entityTypeManager,
    ConfigFactoryInterface $configFactory,
    AccountProxyInterface $currentUser,
    Token $token,
    StateInterface $state,
    LanguageManagerInterface $languageManager,
    EntityRepositoryInterface $entityRepository,
  ) {
    $this->entityTypeManager = $entityTypeManager;
    $this->configFactory = $configFactory;
    $this->currentUser = $currentUser;
    $this->token = $token;
    $this->state = $state;
    $this->languageManager = $languageManager;
    $this->entityRepository = $entityRepository;
  }

  /**
   * {@inheritDoc}
   */
  public function getCertificatInfos($quiz_nid) {
    $quiz = $this->entityTypeManager->getStorage('node')->load($quiz_nid);
    $langcode = $this->languageManager->getCurrentLanguage()->getId();
    $default_langcode = $this->languageManager->getDefaultLanguage()->getId();
    if ($quiz instanceof NodeInterface) {
      // Get quiz label.
      $translated_quiz = $this->entityRepository->getTranslationFromContext($quiz, $langcode);
      $title = $translated_quiz->label();
      // Get current user infos.
      $user = $this->entityTypeManager->getStorage('user')->load($this->currentUser->id());
      // The name fields come with vactory_user, which this module does not
      // require: without them, the file name has no name part.
      $first_name = $user->hasField('field_first_name') ? $user->get('field_first_name')->value : NULL;
      $last_name = $user->hasField('field_last_name') ? $user->get('field_last_name')->value : NULL;
      $first_name = !empty($first_name) ? str_replace(' ', '', $first_name) : $first_name;
      $last_name = !empty($last_name) ? str_replace(' ', '', $last_name) : $last_name;
      // Get module settings.
      $config = $this->configFactory->get('vactory_quiz_certificat.settings');
      $config_translation = $config;
      if ($langcode !== $default_langcode) {
        $config_translation = $this->languageManager->getLanguageConfigOverride($langcode, 'vactory_quiz_certificat.settings');
        if (empty($config_translation->get('certificat_body'))) {
          $config_translation = $config;
        }
      }
      $config_translation = !$config_translation ? $this->configFactory->get('vactory_quiz_certificat.settings') : $config_translation;
      $orientation = $config->get('orientation');
      $certificat_body = $config_translation->get('certificat_body')['value'];
      // Set MPDF options.
      $mpdf_options = [];
      if ($orientation !== 'default') {
        $mpdf_options['format'] = 'A4-L';
      }
      // Rpelace token in certificat body.
      $html_output = $this->token->replace($certificat_body, ['quiz_title' => $title] + $this->userNameTokens($user));
      // Generate file name.
      $output_file = $this->buildOutputFile($first_name, $last_name, $user->id(), new \DateTime('now'));
      return [
        'html_output' => $html_output,
        'output_file' => $output_file,
        'mpdf_options' => $mpdf_options,
      ];
    }
    else {
      throw new InvalidArgumentException('Invalid quiz ID argument "' . $quiz_nid . '"');
    }
  }

  /**
   * Data of the name tokens of the certificate and of the mail.
   *
   * Tokens [quiz:user_first_name] and [quiz:user_last_name]. The name fields
   * come with vactory_user, which this module does not require: without
   * them, the first name is the display name and the last name is empty
   * (Redmine #71442).
   *
   * @param \Drupal\user\UserInterface $user
   *   The user who passed the quiz.
   *
   * @return array
   *   Token data, keyed quiz_user_first_name and quiz_user_last_name.
   */
  public function userNameTokens(UserInterface $user): array {
    return [
      'quiz_user_first_name' => $user->hasField('field_first_name') ? $user->get('field_first_name')->value : $user->getDisplayName(),
      'quiz_user_last_name' => $user->hasField('field_last_name') ? $user->get('field_last_name')->value : '',
    ];
  }

  /**
   * Builds the URI of a new certificate file.
   *
   * The name carries the account ID and a random part: two users with the
   * same name who pass a quiz in the same second get distinct files, and a
   * name cannot be deduced from another one. Only new files are concerned:
   * the values already recorded in the quiz history are never rewritten.
   *
   * @param string|null $first_name
   *   First name of the user, if any.
   * @param string|null $last_name
   *   Last name of the user, if any.
   * @param int|string $uid
   *   ID of the user who gets the certificate.
   * @param \DateTimeInterface $time
   *   Generation time.
   *
   * @return string
   *   The URI, in "private://quiz_certificat/<year>-<month>".
   */
  public function buildOutputFile($first_name, $last_name, $uid, \DateTimeInterface $time): string {
    $file_name = !empty($first_name) ? $first_name . '-' : '';
    $file_name .= !empty($last_name) ? $last_name . '-' : '';
    $file_name .= 'Certif-' . $time->format('U') . '-' . (int) $uid . '-' . bin2hex(random_bytes(8)) . '.pdf';
    return 'private://quiz_certificat/' . $time->format('Y-m') . '/' . $file_name;
  }

}
