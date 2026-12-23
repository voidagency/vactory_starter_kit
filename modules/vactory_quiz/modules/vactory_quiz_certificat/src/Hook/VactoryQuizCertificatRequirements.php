<?php

namespace Drupal\vactory_quiz_certificat\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StreamWrapper\StreamWrapperManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Requirements of vactory_quiz_certificat, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_quiz_certificat_requirements() (Redmine #73149).
 */
class VactoryQuizCertificatRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly StreamWrapperManagerInterface $streamWrapperManager,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    // Only the html2pdf method writes files (Redmine #71157).
    if ($this->configFactory->get('vactory_quiz_certificat.settings')->get('method') !== 'html2pdf') {
      return [];
    }
    if ($this->streamWrapperManager->isValidScheme('private')) {
      return [];
    }
    return [
      'vactory_quiz_certificat_private_path' => [
        'title' => $this->t('Quiz certificates'),
        'value' => $this->t('Private file path not set'),
        'description' => $this->t('Quiz certificates are generated as PDF files in the private file directory, which is not configured: no certificate is generated. Set @setting in settings.php, to a directory the web server can write to, then rebuild the caches.', [
          '@setting' => "\$settings['file_private_path']",
        ]),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

}
