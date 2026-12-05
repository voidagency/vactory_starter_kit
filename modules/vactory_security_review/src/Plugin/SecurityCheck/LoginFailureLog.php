<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;

/**
 * Checks whether authentication failures log is enabled.
 */
#[SecurityCheck(
  id: 'auth_failure_log',
  title: new TranslatableMarkup("Authentication failure logs"),
  description: new TranslatableMarkup("Authentication failure logs"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("Authentication failures log is enabled."),
  failure_message: new TranslatableMarkup('Authentication failures log is not enabled, <a href="/admin/config/security-review">Enable it now</a>'),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("All authentication activities, whether successful or unsuccessful, must be recorded."),
  ]
)]
class LoginFailureLog extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    return [$this->settingResult('log_failed_auth'), [], NULL];
  }

}
