<?php

namespace Drupal\vactory_sms_sender\Plugin\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * VActory SMS Sender Module settings.
 */
class VactorySmsSenderSettings extends ConfigFormBase {

  /**
   * {@inheritDoc}
   */
  protected function getEditableConfigNames() {
    return ['vactory_sms_sender.settings'];
  }

  /**
   * {@inheritDoc}
   */
  public function getFormId() {
    return 'vactory_sms_sender_settings';
  }

  /**
   * {@inheritDoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $config = \Drupal::config('vactory_sms_sender.settings');
    $form = parent::buildForm($form, $form_state);

    // Auto configure according to given API provider.
    $form['infobip_settings'] = [
      '#type' => 'submit',
      '#value' => $this->t('Configure according to Infobip'),
      '#name' => 'infobip',
      '#submit' => [[$this, 'autoConfigurateSubmit']],
      '#limit_validation_errors' => [],
    ];
    $form['twilio_settings'] = [
      '#type' => 'submit',
      '#value' => $this->t('Configure according to Twilio'),
      '#name' => 'twilio',
      '#submit' => [[$this, 'autoConfigurateSubmit']],
      '#limit_validation_errors' => [],
    ];

    $form['endpoint'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Endpoint'),
      '#required' => TRUE,
      '#default_value' => $config->get('endpoint'),
    ];
    $form['from'] = [
      '#type' => 'textfield',
      '#title' => $this->t('SMS from'),
      '#required' => TRUE,
      '#description' => $this->t('Enter a number or string which will appears as sender of SMS'),
      '#default_value' => $config->get('from'),
    ];
    $form['authorization'] = [
      '#type' => 'select',
      '#title' => $this->t('Authorization'),
      '#options' => [
        'no_auth' => $this->t('No Auth'),
        'api_key' => $this->t('API Key'),
        'bearer' => $this->t('Bearer Token'),
        'basic' => $this->t('Basic Auth'),
      ],
      '#empty_option' => $this->t('- Select -'),
      '#required' => TRUE,
      '#description' => $this->t('Select authorization type'),
      '#default_value' => $config->get('authorization'),
    ];

    // Authorization setting wrapper.
    $form['authorization_settings'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Authorization Settings'),
      '#required' => TRUE,
      '#states' => [
        'visible' => [
          '#edit-authorization' => [
            ['value' => 'api_key'],
            ['value' => 'bearer'],
            ['value' => 'basic'],
          ],
        ],
      ],
    ];
    $form['authorization_settings']['api_access_token'] = $this->secretElement('api_access_token', $this->t('API Key / Token')) + [
      '#states' => [
        'visible' => [
          '#edit-authorization' => [
            ['value' => 'api_key'],
            ['value' => 'bearer'],
          ],
        ],
      ],
    ];
    $form['authorization_settings']['api_key_add_to'] = [
      '#type' => 'select',
      '#title' => $this->t('Add to'),
      '#options' => [
        'header' => $this->t('Header (Default)'),
        'query' => $this->t('Query Params'),
      ],
      '#default_value' => !empty($config->get('api_key_add_to')) ? $config->get('api_key_add_to') : 'header',
      '#states' => [
        'visible' => [
          '#edit-authorization' => ['value' => 'api_key'],
        ],
      ],
    ];
    $form['authorization_settings']['api_key_query_param_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Key query param name'),
      '#description' => 'The API query param name. <strong>Example</strong>: If the value is "toto" so API Key query param will be <strong>https://example.com?toto=ApiKeyHere</strong>',
      '#states' => [
        'visible' => [
          '#edit-authorization' => ['value' => 'api_key'],
          '#edit-api-key-add-to' => ['value' => 'query'],
        ],
      ],
      '#default_value' => $config->get('api_key_query_param_name'),
    ];
    $form['authorization_settings']['api_key_header_prefix'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Key header prefix'),
      '#description' => 'This will prefix the API key in Authorization header section. <strong>Example</strong>: if the value is "App" so the header will have: <strong>Authorization: App ApiKeyHere</strong> ',
      '#states' => [
        'visible' => [
          '#edit-authorization' => ['value' => 'api_key'],
          '#edit-api-key-add-to' => ['value' => 'header'],
        ],
      ],
      '#default_value' => $config->get('api_key_header_prefix'),
    ];
    $form['authorization_settings']['basic_auth_username'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Username'),
      '#states' => [
        'visible' => [
          '#edit-authorization' => ['value' => 'basic'],
        ],
      ],
      '#default_value' => $config->get('basic_auth_username'),
    ];
    $form['authorization_settings']['basic_auth_password'] = $this->secretElement('basic_auth_password', $this->t('Password')) + [
      '#states' => [
        'visible' => [
          '#edit-authorization' => ['value' => 'basic'],
        ],
      ],
    ];

    $form['api_content_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Content type Header'),
      '#options' => [
        'json' => $this->t('JSON'),
        'form_params' => $this->t('x-www-form-urlencoded'),
      ],
      '#empty_option' => $this->t('- Select -'),
      '#default_value' => $config->get('api_content_type'),
      '#required' => TRUE,
    ];
    $data_keys = $config->get('data_keys');
    $data_keys_value = '';
    if (!empty($data_keys)) {
      $counter = 0;
      foreach ($data_keys as $key => $value) {
        $counter++;
        $data_keys_value .= $key . '|' . $value;
        $data_keys_value .= $counter < count($data_keys) ? PHP_EOL : '';
      }
    }
    $form['data_keys'] = [
      '#type' => 'textarea',
      '#title' => $this->t('API Data keys mapping'),
      '#default_value' => !empty($data_keys_value) ? $data_keys_value : $this->getApiDataKeysDefaultValue(),
      '#description' => 'Enter your API SMS data keys in format sms_from_key|ApiExpectedFromKeyHere. <strong>Example</strong>: For infobip API SMS from key is "from" so enter  <strong>sms_from_key|from</strong>',
    ];

    return $form;
  }

  /**
   * The element of a secret, never sent back to the browser.
   *
   * @param string $key
   *   The setting: api_access_token or basic_auth_password.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup $title
   *   The title of the element.
   */
  protected function secretElement(string $key, TranslatableMarkup $title): array {
    if (vactory_sms_sender_secret_is_overridden($key)) {
      return [
        '#type' => 'item',
        '#title' => $title,
        '#markup' => $this->t('This secret is set in settings.php.'),
      ];
    }
    $help = $this->t("Set it in settings.php rather than here, so that it is not exported with the config: \$config['vactory_sms_sender.settings']['@key'] = getenv('...'); A secret saved here is deprecated and will no longer be read in vactory_starter_kit 3.6.0.", ['@key' => $key]);
    $stored = (string) $this->config('vactory_sms_sender.settings')->get($key);
    return [
      '#type' => 'password',
      '#title' => $title,
      // No password of the browser filled in, which would replace the secret.
      '#attributes' => ['autocomplete' => 'new-password'],
      '#description' => $stored !== '' ? $this->t('A value is set; keep the field blank to keep it.') . ' ' . $help : $help,
    ];
  }

  /**
   * The secret to save: settings.php wins, a blank field keeps the stored one.
   *
   * @param string $key
   *   The setting: api_access_token or basic_auth_password.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  protected function secretToSave(string $key, FormStateInterface $form_state): string {
    if (vactory_sms_sender_secret_is_overridden($key)) {
      // The secret of settings.php is used: none is kept in the config.
      return '';
    }
    $typed = trim((string) $form_state->getValue($key));
    if ($typed === '') {
      return (string) $this->config('vactory_sms_sender.settings')->get($key);
    }
    vactory_sms_sender_secret_deprecated($key);
    $this->messenger()->addWarning($this->t('The secret @key is saved in the config, exported with it: set it in settings.php instead.', ['@key' => $key]));
    return $typed;
  }

  /**
   * Whether a secret is given: typed, stored or set in settings.php.
   *
   * @param string $key
   *   The setting: api_access_token or basic_auth_password.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The state of the form.
   */
  protected function hasSecret(string $key, FormStateInterface $form_state): bool {
    return vactory_sms_sender_secret_is_overridden($key)
      || trim((string) $form_state->getValue($key)) !== ''
      || (string) $this->config('vactory_sms_sender.settings')->get($key) !== '';
  }

  /**
   * {@inheritDoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);

    // API authorization type validation.
    $authorization_type = $form_state->getValue('authorization');
    if (in_array($authorization_type, ['api_key', 'bearer'])) {
      $api_key_add_to = $form_state->getValue('api_key_add_to');
      $api_key_query_param_name = $form_state->getValue('api_key_query_param_name');
      if (!$this->hasSecret('api_access_token', $form_state)) {
        $form_state->setErrorByName('api_access_token', $this->t('API Key / Token Field is required'));
      }
      if ($api_key_add_to === 'query' && empty($api_key_query_param_name)) {
        $form_state->setErrorByName('api_key_query_param_name', $this->t('API Key query param name field is required'));
      }
    }
    if ($authorization_type === 'basic') {
      $basic_auth_username = $form_state->getValue('basic_auth_username');
      if (empty($basic_auth_username)) {
        $form_state->setErrorByName('basic_auth_username', $this->t('Basic Auth username field is required'));
      }
      if (!$this->hasSecret('basic_auth_password', $form_state)) {
        $form_state->setErrorByName('basic_auth_password', $this->t('Basic Auth password field is required'));
      }
    }

    // API data keys validation.
    $data_keys = $form_state->getValue('data_keys');
    $data_keys = preg_split('/\r\n|\r|\n/', $data_keys);
    $final_data_keys = [];
    foreach ($data_keys as $data_key) {
      $data_key = explode('|', $data_key);
      $final_data_keys[$data_key[0]] = $data_key[1];
    }
    if (!isset($final_data_keys['sms_from_key']) || empty($final_data_keys['sms_from_key']) || $final_data_keys['sms_from_key'] === 'ApiExpectedFromKeyHere') {
      $form_state->setErrorByName('data_keys', $this->t('Api data key @key is missing', ['@key' => 'sms_from_key']));
    }
    if (!isset($final_data_keys['sms_to_key']) || empty($final_data_keys['sms_to_key']) || $final_data_keys['sms_to_key'] === 'ApiExpectedToKeyHere') {
      $form_state->setErrorByName('data_keys', $this->t('Api data key @key is missing', ['@key' => 'sms_to_key']));
    }
    if (!isset($final_data_keys['sms_body_key']) || empty($final_data_keys['sms_body_key']) || $final_data_keys['sms_body_key'] === 'ApiExpectedBodyKeyHere') {
      $form_state->setErrorByName('data_keys', $this->t('Api data key @key is missing', ['@key' => 'sms_body_key']));
    }
  }

  /**
   * {@inheritDoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    parent::submitForm($form, $form_state);
    $authorization = $form_state->getValue('authorization');
    $api_key_add_to = $form_state->getValue('api_key_add_to');
    $api_key_query_param_name = $form_state->getValue('api_key_query_param_name');
    $api_key_header_prefix = $form_state->getValue('api_key_header_prefix');
    $basic_auth_username = $form_state->getValue('basic_auth_username');
    // The secrets are never sent to the browser: a blank field keeps them.
    $api_access_token = in_array($authorization, ['api_key', 'bearer'], TRUE) ? $this->secretToSave('api_access_token', $form_state) : '';
    $basic_auth_password = $authorization === 'basic' ? $this->secretToSave('basic_auth_password', $form_state) : '';
    $api_content_type = $form_state->getValue('api_content_type');

    // Clean unused config.
    $clean_all_auth = FALSE;
    switch ($authorization) {
      case 'api_key':
        $basic_auth_username = '';
        $basic_auth_password = '';
        if ($api_key_add_to === 'header') {
          $api_key_query_param_name = '';
        }
        else {
          $api_key_header_prefix = '';
        }
        break;

      case 'bearer':
        $api_key_add_to = '';
        $api_key_query_param_name = '';
        $api_key_header_prefix = '';
        $basic_auth_username = '';
        $basic_auth_password = '';
        break;

      case 'basic':
        $api_access_token = '';
        $api_key_add_to = '';
        $api_key_query_param_name = '';
        $api_key_header_prefix = '';
        break;

      default:
        $clean_all_auth = TRUE;
        break;
    }

    // Format API data keys.
    $data_keys = $form_state->getValue('data_keys');
    $data_keys = preg_split('/\r\n|\r|\n/', $data_keys);
    $final_data_keys = [];
    foreach ($data_keys as $data_key) {
      $data_key = explode('|', $data_key);
      $final_data_keys[$data_key[0]] = $data_key[1];
    }

    // Get module config editable.
    $config = \Drupal::configFactory()->getEditable('vactory_sms_sender.settings');
    $config->set('endpoint', $form_state->getValue('endpoint'))
      ->set('from', $form_state->getValue('from'))
      ->set('authorization', $authorization)
      ->set('api_access_token', !$clean_all_auth ? $api_access_token : '')
      ->set('api_key_add_to', !$clean_all_auth ? $api_key_add_to : '')
      ->set('api_key_query_param_name', !$clean_all_auth ? $api_key_query_param_name : '')
      ->set('api_key_header_prefix', !$clean_all_auth ? $api_key_header_prefix : '')
      ->set('basic_auth_username', !$clean_all_auth ? $basic_auth_username : '')
      ->set('basic_auth_password', !$clean_all_auth ? $basic_auth_password : '')
      ->set('api_content_type', $api_content_type)
      ->set('data_keys', $final_data_keys)
      ->save();
  }

  /**
   * Get API data default keys.
   */
  public function getApiDataKeysDefaultValue() {
    return <<<EOD
      sms_from_key|ApiExpectedFromKeyHere
      sms_to_key|ApiExpectedToKeyHere
      sms_body_key|ApiExpectedBodyKeyHere
      EOD;
  }

  /**
   * Auto configure module depending to SMS API provider Twilio or Infobip.
   */
  public function autoConfigurateSubmit(array &$form, FormStateInterface $form_state) {
    $triggering_element = $form_state->getTriggeringElement();
    $name = $triggering_element['#name'] ?? '';
    if (!empty($name) && in_array($name, ['infobip', 'twilio'])) {
      if ($name === 'infobip') {
        // Infobip Settings example.
        // The base URL and the API key are those of the account of the site.
        $endpoint = 'https://BASE_URL.api.infobip.com/sms/2/text/single';
        $authorization = 'api_key';
        $api_key_add_to = 'header';
        $api_key_query_param_name = '';
        $api_key_header_prefix = 'App';
        $basic_auth_username = '';
        $api_content_type = 'json';
        $from = 'Vactory';
        $final_data_keys = [
          'sms_from_key' => 'from',
          'sms_to_key' => 'to',
          'sms_body_key' => 'text',
        ];
      }
      else {
        // Twilio Settings example.
        // The account SID and the auth token are those of the account of the
        // site.
        $endpoint = 'https://api.twilio.com/2010-04-01/Accounts/ACCOUNT_SID/Messages.json';
        $authorization = 'basic';
        $api_key_add_to = '';
        $api_key_query_param_name = '';
        $api_key_header_prefix = '';
        $basic_auth_username = 'ACCOUNT_SID';
        $api_content_type = 'form_params';
        $from = 'Vactory';
        $final_data_keys = [
          'sms_from_key' => 'From',
          'sms_to_key' => 'To',
          'sms_body_key' => 'Body',
        ];
      }

      $config = \Drupal::configFactory()->getEditable('vactory_sms_sender.settings');
      $config->set('endpoint', $endpoint)
        ->set('from', $from)
        ->set('authorization', $authorization)
        // The preset writes no secret: the one of another provider is
        // removed, the new one is typed or set in settings.php.
        ->set('api_access_token', '')
        ->set('api_key_add_to', $api_key_add_to)
        ->set('api_key_query_param_name', $api_key_query_param_name)
        ->set('api_key_header_prefix', $api_key_header_prefix)
        ->set('basic_auth_username', $basic_auth_username)
        ->set('basic_auth_password', '')
        ->set('api_content_type', $api_content_type)
        ->set('data_keys', $final_data_keys)
        ->save();
      $this->messenger()->addStatus($this->t('Settings preset: complete the endpoint and the credentials of the account of the site.'));
    }
  }

}
