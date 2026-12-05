<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;
use Drupal\security_review\CheckResult;

/**
 * Checks that the migrate administration surface is not exposed.
 */
#[SecurityCheck(
  id: 'migrate_admin_surface',
  title: new TranslatableMarkup("Migrate administration surface"),
  description: new TranslatableMarkup("Migrate administration surface"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("The migrate UI is restricted to Drush and no non-admin role can import configuration or manage migrations."),
  failure_message: new TranslatableMarkup("The migrate administration surface is exposed. Review the findings below."),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup('Migrations run arbitrary process plugins and configuration import can create them, so both grant code execution to whoever can reach them. The migrate UI must be denied over HTTP (use Drush), and only the administrator role should hold "import configuration", "synchronize configuration" or "administer migrations".'),
  ]
)]
class MigrateAdminSurface extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    $findings = [];
    if (!$this->moduleHandler->moduleExists('vactory_admin_hardening')) {
      $findings[] = 'The "vactory_admin_hardening" module is not installed: the migrate administration UI is reachable over HTTP. Migrations should be run through Drush only.';
    }
    // No non-admin role should be able to import configuration or manage
    // migrations. The admin role (uid 1 / "is_admin") is expected to have them.
    $dangerous = [
      'import configuration',
      'synchronize configuration',
      'administer migrations',
    ];
    foreach ($this->entityTypeManager->getStorage('user_role')->loadMultiple() as $role) {
      if ($role->isAdmin()) {
        continue;
      }
      foreach ($dangerous as $permission) {
        if ($role->hasPermission($permission)) {
          $findings[] = sprintf('Role "%s" holds the "%s" permission.', $role->id(), $permission);
        }
      }
    }
    return [empty($findings) ? CheckResult::SUCCESS : CheckResult::FAIL, $findings, NULL];
  }

}
