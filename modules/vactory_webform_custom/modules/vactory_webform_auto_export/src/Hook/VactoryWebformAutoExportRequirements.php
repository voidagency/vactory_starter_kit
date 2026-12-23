<?php

namespace Drupal\vactory_webform_auto_export\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\vactory_webform_auto_export\Controller\SFTPController;

/**
 * Requirements of vactory_webform_auto_export, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_webform_auto_export_requirements() (Redmine #73173).
 */
class VactoryWebformAutoExportRequirements {

  use StringTranslationTrait;

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    // Either phpseclib 3 or phpseclib 2 (Redmine #71572).
    if (SFTPController::sftpClass()) {
      return [];
    }
    return [
      'vactory_webform_auto_export_dependencies' => [
        'title' => $this->t('Vactory Webform Auto Exports'),
        'description' => $this->t('Please install the "PHP Secure Communications Library (phpseclib)" using "composer require phpseclib/phpseclib:^3.0" or check <a href="@link">@link</a> for more details, if you wish to enable SFTP transfer of generated CSV files.', ['@link' => 'https://github.com/phpseclib/phpseclib']),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
