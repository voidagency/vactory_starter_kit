<?php

namespace Drupal\Tests\vactory_security_review\Kernel;

use Drupal\Core\Site\Settings;
use Drupal\KernelTests\KernelTestBase;
use Drupal\security_review\CheckResult;

/**
 * The Vactory checks run through security_review.
 *
 * @group vactory_security_review
 */
class VactorySecurityChecksTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'security_review',
    'vactory_security_review',
  ];

  /**
   * {@inheritdoc}
   *
   * Security_review 3 ships no schema for security_review.checks, where the
   * module keeps log_failed_auth and log_user_privileges_change.
   */
  // phpcs:ignore DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema
  protected $strictConfigSchema = FALSE;

  /**
   * Ids of the checks of the module (machine names of security_review 2).
   */
  private const CHECKS = [
    'auth_failure_log',
    'user_privileges_log',
    'migrate_admin_surface',
    'front_ssl_cert_validation',
    'back_ssl_cert_validation',
    'back_hsts_validation',
    'front_hsts_validation',
    'front_hcsp_validation',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installConfig(['system', 'user', 'security_review']);
  }

  /**
   * The checks are listed and run by security_review, with their messages.
   */
  public function testChecksRun(): void {
    // No URL settings: the SSL and header checks fail without a request.
    new Settings([]);
    $manager = $this->container->get('plugin.manager.security_review.security_check');
    foreach (self::CHECKS as $id) {
      $this->assertTrue($manager->hasDefinition($id), "Check $id.");
    }

    $checks = array_map([$manager, 'createInstance'], self::CHECKS);
    $this->container->get('security_review')->runChecks($checks);
    $checks = array_combine(self::CHECKS, $checks);

    $this->assertSame(CheckResult::FAIL, $checks['auth_failure_log']->getResult()['result']);
    $this->assertStringContainsString('not enabled', $checks['auth_failure_log']->getStatusMessage(CheckResult::FAIL));
    $this->assertSame(CheckResult::FAIL, $checks['front_ssl_cert_validation']->getResult()['result']);
    $this->assertSame(
      'SSL validation: BASE_FRONTEND_URL env variable is not defined! Please define it first then try again, example: BASE_FRONTEND_URL=https://www.example.com',
      $checks['front_ssl_cert_validation']->getStatusMessage(CheckResult::FAIL)
    );

    $this->config('security_review.checks')->set('log_failed_auth', TRUE)->save();
    $this->container->get('security_review')->runChecks([$checks['auth_failure_log']]);
    $this->assertSame(CheckResult::SUCCESS, $checks['auth_failure_log']->getResult()['result']);
  }

}
