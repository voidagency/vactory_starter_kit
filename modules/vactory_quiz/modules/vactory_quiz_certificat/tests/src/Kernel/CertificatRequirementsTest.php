<?php

namespace Drupal\Tests\vactory_quiz_certificat\Kernel;

use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the status report entry of the module (Redmine #71157).
 *
 * The private file path is not set in this test: "private://" is unknown.
 *
 * @group vactory_quiz_certificat
 */
#[RunTestsInSeparateProcesses]
class CertificatRequirementsTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'vactory_quiz_certificat',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Load the REQUIREMENT_* constants the way core does.
    include_once $this->root . '/core/includes/install.inc';
    $this->container->get('module_handler')
      ->loadInclude('vactory_quiz_certificat', 'install');
  }

  /**
   * Sets the generation method of the module settings.
   */
  protected function setMethod(string $method): void {
    $this->config('vactory_quiz_certificat.settings')
      ->set('method', $method)
      ->save();
  }

  /**
   * The html2pdf method without private file path is an error.
   */
  public function testMissingPrivatePathIsReported(): void {
    $this->setMethod('html2pdf');
    $requirements = vactory_quiz_certificat_requirements('runtime');

    $this->assertArrayHasKey('vactory_quiz_certificat_private_path', $requirements);
    $requirement = $requirements['vactory_quiz_certificat_private_path'];
    $this->assertSame(REQUIREMENT_ERROR, $requirement['severity']);
    $this->assertStringContainsString('file_private_path', (string) $requirement['description']);
    // Only the status report is concerned.
    $this->assertSame([], vactory_quiz_certificat_requirements('install'));
    $this->assertSame([], vactory_quiz_certificat_requirements('update'));
  }

  /**
   * The browser print method writes no file: nothing to report.
   */
  public function testOtherMethodIsNotConcerned(): void {
    $this->setMethod('browser_print');
    $this->assertSame([], vactory_quiz_certificat_requirements('runtime'));
  }

  /**
   * The status report line, as /admin/reports/status reads it (#73149).
   *
   * Read through the requirements of the system manager: hook_requirements()
   * before Drupal 11.3, hook_runtime_requirements() from 11.3.
   */
  public function testStatusReportLine(): void {
    // The system module reads the info of the install profile, which a kernel
    // test does not install.
    $this->setInstallProfile('');
    // The requirements of system load the anonymous user.
    $this->installEntitySchema('user');
    $this->setMethod('html2pdf');
    $line = $this->container->get('system.manager')->listRequirements()['vactory_quiz_certificat_private_path'];
    // An enum from Drupal 11.2 (hook_runtime_requirements()), the integer
    // before.
    $severity = $line['severity'];
    $this->assertSame([
      'title' => 'Quiz certificates',
      'value' => 'Private file path not set',
      'description' => "Quiz certificates are generated as PDF files in the private file directory, which is not configured: no certificate is generated. Set \$settings[&#039;file_private_path&#039;] in settings.php, to a directory the web server can write to, then rebuild the caches.",
      'severity' => REQUIREMENT_ERROR,
    ], [
      'title' => (string) $line['title'],
      'value' => (string) $line['value'],
      'description' => (string) $line['description'],
      'severity' => $severity instanceof \BackedEnum ? $severity->value : $severity,
    ]);

    $this->setMethod('browser_print');
    $this->assertArrayNotHasKey('vactory_quiz_certificat_private_path', $this->container->get('system.manager')->listRequirements());
  }

}
