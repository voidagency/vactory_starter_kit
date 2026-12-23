<?php

namespace Drupal\vactory_decoupled\Hook;

use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Site\Settings;
use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\vactory_decoupled\SimpleOauthAuthenticationProvider;

/**
 * Requirements of vactory_decoupled, for the status report.
 *
 * Drupal 11.3 and later run this hook; earlier versions run
 * vactory_decoupled_requirements() (Redmine #73149).
 */
class VactoryDecoupledRequirements {

  use StringTranslationTrait;

  public function __construct(
    protected readonly StateInterface $state,
  ) {}

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtime(): array {
    return $this->socialAudiences() + $this->keycloakAudience();
  }

  /**
   * Google and Facebook tokens refused for a missing application setting.
   *
   * Redmine #71742: without the application the token must be issued for, a
   * token is refused (401). Reported once such a token was refused, or when
   * only one of the two Facebook settings is set.
   */
  protected function socialAudiences(): array {
    $refused = $this->state->get(SimpleOauthAuthenticationProvider::SOCIAL_AUDIENCE_STATE, []);
    $requirements = [];
    if (isset($refused['google']) && !array_filter((array) Settings::get('GOOGLE_CLIENT_ID', []))) {
      $requirements['vactory_decoupled_google_audience'] = [
        'title' => $this->t('Google token: audience'),
        'value' => $this->t('Not set'),
        'description' => $this->t('<code>GOOGLE_CLIENT_ID</code> is empty: Google tokens of the front are refused (<code>X-Auth-Provider: google</code>, since @date). Set it in settings.php to the Google client id of the front.', [
          '@date' => date('Y-m-d', $refused['google']),
        ]),
        'severity' => RequirementSeverity::Error,
      ];
    }
    $facebook = array_filter([
      (string) Settings::get('FACEBOOK_APP_ID', ''),
      (string) Settings::get('FACEBOOK_APP_SECRET', ''),
    ], 'strlen');
    if (count($facebook) === 1 || (isset($refused['facebook']) && !$facebook)) {
      $requirements['vactory_decoupled_facebook_audience'] = [
        'title' => $this->t('Facebook token: audience'),
        'value' => $this->t('Not set'),
        'description' => $this->t('<code>FACEBOOK_APP_ID</code> and <code>FACEBOOK_APP_SECRET</code> are not both set: Facebook tokens of the front are refused (<code>X-Auth-Provider: facebook</code>). Set both in settings.php, for the Facebook application of the front.'),
        'severity' => RequirementSeverity::Error,
      ];
    }
    return $requirements;
  }

  /**
   * Keycloak used without an audience.
   */
  protected function keycloakAudience(): array {
    if (!Settings::get('KEYCLOAK_ISSUER') || Settings::get('KEYCLOAK_AUDIENCE')) {
      return [];
    }
    // Redmine #71367: without an audience, a token issued for any client of
    // the realm logs in. Required from 3.5.0.
    return [
      'vactory_decoupled_keycloak_audience' => [
        'title' => $this->t('Keycloak: audience'),
        'value' => $this->t('Not set'),
        'description' => $this->t('<code>KEYCLOAK_AUDIENCE</code> is empty: a Keycloak token issued for any client of the realm is accepted. Set it in settings.php to the client id of the front. It will be required in vactory_starter_kit 3.5.0.'),
        'severity' => RequirementSeverity::Warning,
      ],
    ];
  }

}
