<?php

namespace Drupal\vactory_icon\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;

/**
 * Requirements of vactory_icon, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_icon_requirements() (Redmine #73034).
 */
class VactoryIconRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    if ($this->configFactory->get('vactory_icon.settings')->get('provider_plugin')) {
      return [];
    }
    return [
      'vactory_icon' => [
        'title' => $this->t('Icons'),
        'description' => $this->t('No icon provider plugin has been found, Please configure the desired icon provider plugin at /admin/config/content/vactory-icon'),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
