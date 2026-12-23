<?php

namespace Drupal\Tests\vactory_decoupled\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_decoupled\SimpleOauthAuthenticationProvider;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Status report: audiences of the tokens of the front (Redmine #73149).
 *
 * Read as /admin/reports/status and drush rq read it: through the
 * requirements of the system manager, whichever hook reports the lines
 * (hook_requirements() before Drupal 11.3, hook_runtime_requirements() from
 * 11.3). The audiences themselves are tested by SimpleOauthSocialTest and
 * SimpleOauthKeycloakTest (Redmine #71742, #71367).
 *
 * @group vactory_decoupled
 */
#[RunTestsInSeparateProcesses]
class AudienceStatusReportTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  // phpcs:disable DrupalPractice.Objects.StrictSchemaDisabled.StrictConfigSchema

  /**
   * Off: the config shipped by the profile still fails its schema.
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads the
   * status report, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  // phpcs:enable

  /**
   * Keys of the lines of the module in the status report.
   */
  protected const KEYS = [
    'vactory_decoupled_google_audience',
    'vactory_decoupled_facebook_audience',
    'vactory_decoupled_keycloak_audience',
  ];

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies(['vactory_decoupled']);
    // The install profile is an installed module on a site: the requirements
    // of system read it.
    $this->enableModules(['vactory_starter_kit']);
  }

  /**
   * The lines of the module, as strings and integer severities.
   */
  protected function lines(): array {
    $report = $this->container->get('system.manager')->listRequirements();
    $lines = [];
    foreach (array_intersect_key($report, array_flip(static::KEYS)) as $key => $line) {
      // An enum from Drupal 11.2 (hook_runtime_requirements()), the integer
      // before.
      $severity = $line['severity'];
      $lines[$key] = [
        'title' => (string) $line['title'],
        'value' => (string) $line['value'],
        'description' => (string) $line['description'],
        'severity' => $severity instanceof \BackedEnum ? $severity->value : $severity,
      ];
    }
    ksort($lines);
    return $lines;
  }

  /**
   * Nothing configured, nothing refused: no line.
   */
  public function testNothingToReport(): void {
    $this->assertSame([], $this->lines());
    $this->setSetting('GOOGLE_CLIENT_ID', 'client-a');
    $this->setSetting('FACEBOOK_APP_ID', '1234');
    $this->setSetting('FACEBOOK_APP_SECRET', 'app-secret');
    $this->setSetting('KEYCLOAK_ISSUER', 'https://sso.example.test/realms/main');
    $this->setSetting('KEYCLOAK_AUDIENCE', 'front');
    $this->assertSame([], $this->lines());
  }

  /**
   * Each missing audience is a line.
   */
  public function testMissingAudiences(): void {
    $refused = mktime(12, 0, 0, 12, 1, 2026);
    $this->container->get('state')->set(SimpleOauthAuthenticationProvider::SOCIAL_AUDIENCE_STATE, ['google' => $refused]);
    $this->setSetting('FACEBOOK_APP_ID', '1234');
    $this->setSetting('KEYCLOAK_ISSUER', 'https://sso.example.test/realms/main');
    $this->assertSame([
      'vactory_decoupled_facebook_audience' => [
        'title' => 'Facebook token: audience',
        'value' => 'Not set',
        'description' => '<code>FACEBOOK_APP_ID</code> and <code>FACEBOOK_APP_SECRET</code> are not both set: Facebook tokens of the front are refused (<code>X-Auth-Provider: facebook</code>). Set both in settings.php, for the Facebook application of the front.',
        'severity' => REQUIREMENT_ERROR,
      ],
      'vactory_decoupled_google_audience' => [
        'title' => 'Google token: audience',
        'value' => 'Not set',
        'description' => '<code>GOOGLE_CLIENT_ID</code> is empty: Google tokens of the front are refused (<code>X-Auth-Provider: google</code>, since ' . date('Y-m-d', $refused) . '). Set it in settings.php to the Google client id of the front.',
        'severity' => REQUIREMENT_ERROR,
      ],
      'vactory_decoupled_keycloak_audience' => [
        'title' => 'Keycloak: audience',
        'value' => 'Not set',
        'description' => '<code>KEYCLOAK_AUDIENCE</code> is empty: a Keycloak token issued for any client of the realm is accepted. Set it in settings.php to the client id of the front. It will be required in vactory_starter_kit 3.5.0.',
        'severity' => REQUIREMENT_WARNING,
      ],
    ], $this->lines());
  }

}
