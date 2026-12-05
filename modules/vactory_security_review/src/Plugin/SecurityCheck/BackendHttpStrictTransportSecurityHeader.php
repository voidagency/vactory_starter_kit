<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;
use Drupal\security_review\CheckResult;

/**
 * Checks the Strict-Transport-Security header of BASE_BACKOFFICE_URL.
 */
#[SecurityCheck(
  id: 'back_hsts_validation',
  title: new TranslatableMarkup("Backend Strict-Transport-Security header validation"),
  description: new TranslatableMarkup("Backend Strict-Transport-Security header validation"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("The Strict-Transport-Security header is present."),
  failure_message: new TranslatableMarkup("The Strict-Transport-Security header is missing."),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("L'en-tête Strict-Transport-Security garantit que le navigateur ne communique pas avec le serveur via HTTP."),
    new TranslatableMarkup("Cela permet de réduire le risque d'attaques de rétrogradation HTTP telles qu'implémentées par l'outil sslsniff."),
    new TranslatableMarkup("Pistes:"),
    new TranslatableMarkup('On Drupal project, Strict-Transport-Security header could be enabled using Security Kit (seckit) contrib module setting form (/admin/config/system/seckit) in SSL/TLS group field ensure that "HTTP Strict Transport Security" and "Include Subdomains" checkboxes are checked then save configuration.'),
  ]
)]
class BackendHttpStrictTransportSecurityHeader extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    $host = $this->hostFromSetting('BASE_BACKOFFICE_URL');
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        'Backend Strict-Transport-Security header: BASE_BACKOFFICE_URL env variable is not defined! Please define it first then try again, example: BASE_BACKOFFICE_URL=https://backend.example.com',
      ];
    }
    // As before: the characters of '/user' are trimmed from both ends.
    $host = trim($host, '/user');
    $present = $this->hasHeader($host, "https://$host/user", 'Strict-Transport-Security');
    $message = $present
      ? "The Strict-Transport-Security header is present in the response for $host."
      : "The Strict-Transport-Security header is NOT present in the response for $host. If htaccess is enabled for this domain please disable it and try again!";
    return [
      $present ? CheckResult::SUCCESS : CheckResult::FAIL,
      [],
      'Backend Strict-Transport-Security header: ' . $message,
    ];
  }

}
