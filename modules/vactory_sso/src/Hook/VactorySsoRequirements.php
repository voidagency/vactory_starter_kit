<?php

namespace Drupal\vactory_sso\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\vactory_sso\UnverifiedEmailTracker;

/**
 * Requirements of vactory_sso, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_sso_requirements() (Redmine #73149).
 */
class VactorySsoRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly KeyValueFactoryInterface $keyValueFactory,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    $count = count($this->keyValueFactory->get(UnverifiedEmailTracker::COLLECTION)->getAll());
    return [
      'vactory_sso_unverified_email' => [
        'title' => $this->t('SSO: unverified emails'),
        'value' => $count ? $this->formatPlural($count, '1 address refused', '@count addresses refused') : $this->t('No SSO login refused'),
        'description' => $count ? $this->t('The identity provider did not report email_verified = true for these addresses, and the SSO login was refused. List them with <code>drush vactory-sso:unverified-emails</code>, then verify the emails on the identity provider.') : '',
        'severity' => $count ? RequirementSeverity::Warning : RequirementSeverity::OK,
      ],
    ];
  }

}
