<?php

namespace Drupal\vactory_core\Hook;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\vactory_core\KnownHashSalts;
use Drupal\vactory_core\ProfileModuleCopies;

/**
 * Requirements of vactory_core, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_core_requirements() (Redmine #73149).
 */
class VactoryCoreRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly ConfigFactoryInterface $configFactory,
    protected readonly ModuleHandlerInterface $moduleHandler,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return $this->shieldCredentials() + $this->moduleCopies() + $this->hashSalt();
  }

  /**
   * Shield enabled without Basic Auth credentials.
   */
  protected function shieldCredentials(): array {
    if (!$this->moduleHandler->moduleExists('shield')) {
      return [];
    }
    $shield = $this->configFactory->get('shield.settings');
    if (!$shield->get('shield_enable') || $shield->get('credential_provider') !== 'shield') {
      return [];
    }
    $user = (string) $shield->get('credentials.shield.user');
    $pass = (string) $shield->get('credentials.shield.pass');
    if (trim($user) !== '' && trim($pass) !== '') {
      return [];
    }
    return [
      'vactory_core_shield_credentials' => [
        'title' => $this->t('Shield credentials'),
        'value' => $this->t('Empty user or password'),
        'description' => $this->t('Shield is enabled without Basic Auth credentials: anyone can log in with an empty user and password. Set them in the Shield settings.'),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * Hash salt of the site known outside the site (Redmine #73457).
   */
  protected function hashSalt(): array {
    if (!KnownHashSalts::siteSaltIsKnown()) {
      return [];
    }
    return [
      'vactory_core_hash_salt' => [
        'title' => $this->t('Hash salt'),
        'value' => $this->t('Known value, shared with other sites'),
        'description' => $this->t("The hash salt of this site (\$settings['hash_salt']) is known outside this site (written in a project template, or shared with other sites), not a value of its own. Set a new random value in settings.php or in the environment of the site, out of the code repository, then rebuild the caches: the one-time login links and form tokens already issued stop working."),
        'severity' => RequirementSeverity::Error,
      ],
    ];
  }

  /**
   * Modules of the profile loaded from a copy (Redmine #71845).
   */
  protected function moduleCopies(): array {
    $finder = ProfileModuleCopies::create();
    if (!$finder) {
      return [];
    }
    $loaded = array_map(fn($extension) => $extension->getPath(), $this->moduleHandler->getModuleList());
    $copies = $finder->find($loaded);
    if (!$copies) {
      return [];
    }
    $items = [];
    foreach ($copies as $name => $paths) {
      $items[] = $this->t('@name: @loaded loaded instead of @profile', [
        '@name' => $name,
        '@loaded' => $paths['loaded'],
        '@profile' => $paths['profile'],
      ]);
    }
    return [
      'vactory_core_profile_module_copies' => [
        'title' => $this->t('Profile modules replaced by a copy'),
        'value' => $this->formatPlural(count($copies), '1 module', '@count modules'),
        'description' => [
          'intro' => ['#markup' => $this->t('These modules of the profile are loaded from a copy with the same machine name: they no longer receive the fixes nor the database updates of the profile. Remove the copy, or rename it, with the team of the project: <a href=":guide">guide</a>.', [':guide' => ProfileModuleCopies::GUIDE])],
          'list' => ['#theme' => 'item_list', '#items' => $items],
        ],
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
