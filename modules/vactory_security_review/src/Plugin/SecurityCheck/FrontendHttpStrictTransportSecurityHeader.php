<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;
use Drupal\security_review\CheckResult;

/**
 * Checks the Strict-Transport-Security header of BASE_FRONTEND_URL.
 */
#[SecurityCheck(
  id: 'front_hsts_validation',
  title: new TranslatableMarkup("Frontend Strict-Transport-Security header validation"),
  description: new TranslatableMarkup("Frontend Strict-Transport-Security header validation"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("The Strict-Transport-Security header is present."),
  failure_message: new TranslatableMarkup("The Strict-Transport-Security header is missing."),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("L'en-tête Strict-Transport-Security garantit que le navigateur ne communique pas avec le serveur via HTTP."),
    new TranslatableMarkup("Cela permet de réduire le risque d'attaques de rétrogradation HTTP telles qu'implémentées par l'outil sslsniff."),
    new TranslatableMarkup("Pistes:"),
    new TranslatableMarkup("On Nextjs app Strict-Transport-Security header is supposed to be defined in project.config.js file"),
  ]
)]
class FrontendHttpStrictTransportSecurityHeader extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    $host = $this->hostFromSetting('BASE_FRONTEND_URL');
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        'Frontend Strict-Transport-Security header: BASE_FRONTEND_URL env variable is not defined! Please define it first then try again, example: BASE_FRONTEND_URL=https://www.example.com',
      ];
    }
    $present = $this->hasHeader($host, "https://$host", 'Strict-Transport-Security');
    $message = $present
      ? "The Strict-Transport-Security header is present in the response for $host."
      : "The Strict-Transport-Security header is NOT present in the response for $host.";
    return [
      $present ? CheckResult::SUCCESS : CheckResult::FAIL,
      [],
      'Frontend Strict-Transport-Security header: ' . $message,
    ];
  }

}
