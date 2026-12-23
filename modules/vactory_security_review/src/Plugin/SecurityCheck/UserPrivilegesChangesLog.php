<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;

/**
 * Checks whether user's privilege level changes log is enabled.
 */
#[SecurityCheck(
  id: 'user_privileges_log',
  title: new TranslatableMarkup("User privileges changes logs"),
  description: new TranslatableMarkup("User privileges changes logs"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("User's privilege level changes log is enabled."),
  failure_message: new TranslatableMarkup('User\'s privilege level changes log is not enabled, <a href="/admin/config/security-review">Enable it now</a>'),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("All activities or occasions where the user's privilege level changes should be recorded."),
  ]
)]
class UserPrivilegesChangesLog extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    return [$this->settingResult('log_user_privileges_change'), [], NULL];
  }

}
