<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;
use Drupal\security_review\CheckResult;

/**
 * Checks the Content-Security-Policy header of BASE_FRONTEND_URL.
 */
#[SecurityCheck(
  id: 'front_hcsp_validation',
  title: new TranslatableMarkup("Frontend Content-Security-Policy header validation"),
  description: new TranslatableMarkup("Frontend Content-Security-Policy header validation"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("The Content-Security-Policy header is present."),
  failure_message: new TranslatableMarkup("The Content-Security-Policy header is missing."),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("Utiliser l'en-tête X-Frame-Options header ou Content-Security-Policy (CSP) la directive frame-ancestors pour  empêcher le contenu d'être chargé par un site étranger dans un cadre."),
    new TranslatableMarkup("Cela atténue les attaques de Clickjacking."),
    new TranslatableMarkup("Pour les navigateurs plus anciens qui ne prennent pas en charge cet en-tête, ajouter du code Javascript framebusting pour atténuer Clickjacking (bien que cette méthode ne soit pas infaillible et puisse être contournée)."),
    new TranslatableMarkup("On Nextjs app Content-Security-Policy header is supposed to be defined in project.config.js file"),
  ]
)]
class FrontendContentSecurityPolicyHeader extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    $host = $this->hostFromSetting('BASE_FRONTEND_URL');
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        'Frontend Content-Security-Policy header: BASE_FRONTEND_URL env variable is not defined! Please define it first then try again, example: BASE_FRONTEND_URL=https://www.example.com',
      ];
    }
    $present = $this->hasHeader($host, "https://$host", 'Content-Security-Policy');
    $message = $present
      ? "The Content-Security-Policy header is present in the response for $host."
      : "The Content-Security-Policy header is NOT present in the response for $host.";
    return [
      $present ? CheckResult::SUCCESS : CheckResult::FAIL,
      [],
      'Frontend Content-Security-Policy header: ' . $message,
    ];
  }

}
