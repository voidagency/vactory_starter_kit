<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\security_review\Attribute\SecurityCheck;
use Drupal\security_review\CheckResult;

/**
 * Validates the SSL certificate of BASE_BACKOFFICE_URL.
 */
#[SecurityCheck(
  id: 'back_ssl_cert_validation',
  title: new TranslatableMarkup("Backend SSL cert validation"),
  description: new TranslatableMarkup("Backend SSL cert validation"),
  namespace: new TranslatableMarkup("Security Review"),
  success_message: new TranslatableMarkup("SSL certificate is valid."),
  failure_message: new TranslatableMarkup("SSL certificate is invalid."),
  info_message: new TranslatableMarkup("Unexpected result."),
  help: [
    new TranslatableMarkup("Idéalement, HTTPS devrait être utilisé pour l'ensemble de votre application."),
    new TranslatableMarkup("Si vous devez limiter son utilisation, HTTPS doit être appliqué à toutes les pages d'authentification ainsi qu'à toutes les pages une fois l'utilisateur authentifié."),
    new TranslatableMarkup("Si des informations sensibles (par exemple, des informations personnelles) peuvent être soumises avant l'authentification, ces fonctionnalités doivent également être envoyées via HTTPS."),
    new TranslatableMarkup("Toujours créer un lien vers la version HTTPS de l'URL si disponible."),
    new TranslatableMarkup("S'appuyer sur la redirection de HTTP vers HTTPS augmente la possibilité pour un attaquant d'insérer une attaque man-in-the-middle sans éveiller les soupçons de l'utilisateur."),
  ]
)]
class BackendSslCertValidation extends VactorySecurityCheckBase {

  /**
   * {@inheritdoc}
   */
  protected function evaluate(): array {
    $host = $this->hostFromSetting('BASE_BACKOFFICE_URL');
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        'SSL validation: BASE_BACKOFFICE_URL env variable is not defined! Please define it first then try again, example: BASE_BACKOFFICE_URL=https://backend.example.com',
      ];
    }
    $validation = $this->sslValidation($host);
    return [
      $validation['success'] ? CheckResult::SUCCESS : CheckResult::FAIL,
      [],
      'SSL validation: ' . $validation['message'],
    ];
  }

}
