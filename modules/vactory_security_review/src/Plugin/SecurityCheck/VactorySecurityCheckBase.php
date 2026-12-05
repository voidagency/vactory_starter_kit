<?php

namespace Drupal\vactory_security_review\Plugin\SecurityCheck;

use Drupal\Core\Site\Settings;
use Drupal\security_review\CheckResult;
use Drupal\security_review\SecurityCheckBase;

/**
 * Base of the Vactory checks (security_review 3 plugins).
 *
 * A check returns its result, its findings and, optionally, a message that
 * replaces the success / failure message of its definition (checks whose
 * message depends on the site, e.g. the domain tested).
 */
abstract class VactorySecurityCheckBase extends SecurityCheckBase {

  /**
   * Evaluates the check.
   *
   * @return array
   *   [CheckResult constant, findings (list of strings), message or NULL].
   */
  abstract protected function evaluate(): array;

  /**
   * {@inheritdoc}
   */
  protected function doRun(bool $cli): void {
    [$result, $findings, $message] = $this->evaluate() + [NULL, [], NULL];
    $this->state->set($this->getStateVariableName('last_result.message'), $message);
    $this->createResult($result, $findings);
  }

  /**
   * {@inheritdoc}
   */
  public function getStatusMessage(int $status = 0): string {
    $message = $this->state->get($this->getStateVariableName('last_result.message'));
    return $message !== NULL ? (string) $message : parent::getStatusMessage($status);
  }

  /**
   * {@inheritdoc}
   */
  public function getDetails(array $findings, array $hushed = [], bool $returnString = FALSE): array|string {
    if (empty($findings)) {
      return $returnString ? '' : [];
    }
    if ($returnString) {
      return implode("\n", $findings);
    }
    return [
      [
        '#theme' => 'check_evaluation',
        '#finding_items' => $findings,
      ],
    ];
  }

  /**
   * Host of a URL setting (scheme removed), or NULL when not set.
   */
  protected function hostFromSetting(string $name): ?string {
    $url = Settings::get($name);
    return is_string($url) && $url !== '' ? preg_replace('#http[s]?://#', '', $url) : NULL;
  }

  /**
   * SSL certificate validation of a host: ['success' => bool, 'message'].
   */
  protected function sslValidation(string $host): array {
    return \Drupal::service('vactory_security_review.helper')->hasValidSslCert($host);
  }

  /**
   * Whether the HTTPS response of a URL has a header (any case).
   *
   * The request is only sent when the host has a valid certificate.
   */
  protected function hasHeader(string $host, string $url, string $header): bool {
    if (!$this->sslValidation($host)['success']) {
      return FALSE;
    }
    $headers = array_change_key_case(get_headers($url, TRUE) ?: [], CASE_LOWER);
    return isset($headers[strtolower($header)]);
  }

  /**
   * SSL certificate check of the host of a URL setting.
   *
   * @return array
   *   Same as evaluate().
   */
  protected function sslCertificateResult(string $setting, string $example): array {
    $host = $this->hostFromSetting($setting);
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        "SSL validation: $setting env variable is not defined! Please define it first then try again, example: $setting=$example",
      ];
    }
    $validation = $this->sslValidation($host);
    return [
      $validation['success'] ? CheckResult::SUCCESS : CheckResult::FAIL,
      [],
      'SSL validation: ' . $validation['message'],
    ];
  }

  /**
   * Response header check of the host of a URL setting.
   *
   * @param array $check
   *   Keys: setting, example, label, header, path (appended to the host),
   *   trim (characters trimmed from the host), hint (added when missing).
   *
   * @return array
   *   Same as evaluate().
   */
  protected function headerResult(array $check): array {
    $check += ['path' => '', 'trim' => '', 'hint' => ''];
    $host = $this->hostFromSetting($check['setting']);
    if (!$host) {
      return [
        CheckResult::FAIL,
        [],
        "{$check['label']}: {$check['setting']} env variable is not defined! Please define it first then try again, example: {$check['setting']}={$check['example']}",
      ];
    }
    if ($check['trim'] !== '') {
      $host = trim($host, $check['trim']);
    }
    $present = $this->hasHeader($host, "https://$host{$check['path']}", $check['header']);
    $message = $present
      ? "The {$check['header']} header is present in the response for $host."
      : "The {$check['header']} header is NOT present in the response for $host.{$check['hint']}";
    return [$present ? CheckResult::SUCCESS : CheckResult::FAIL, [], "{$check['label']}: $message"];
  }

  /**
   * Result of a check enabled by a setting of security_review.checks.
   */
  protected function settingResult(string $key): int {
    return \Drupal::config('security_review.checks')->get($key) ? CheckResult::SUCCESS : CheckResult::FAIL;
  }

}
