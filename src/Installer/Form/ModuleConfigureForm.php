<?php

namespace Drupal\vactory_starter_kit\Installer\Form;

use Drupal\vactory_starter_kit\OptionalModulesManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provides the site configuration form.
 */
class ModuleConfigureForm extends ConfigFormBase {

  /**
   * The plugin manager.
   *
   * @var \Drupal\vactory_starter_kit\OptionalModulesManager
   */
  protected $optionalModulesManager;

  /**
   * Constructs a \Drupal\system\ConfigFormBase object.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The factory for configuration objects.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager, required by ConfigFormBase in Drupal 11.
   * @param \Drupal\vactory_starter_kit\OptionalModulesManager $optional_modules_manager
   *   The factory for configuration objects.
   */
  public function __construct(ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager, OptionalModulesManager $optional_modules_manager) {
    parent::__construct($config_factory, $typed_config_manager);
    $this->optionalModulesManager = $optional_modules_manager;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('plugin.manager.vactory_decoupled.optional_modules')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'vactory_decoupled_module_configure_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames() {
    return [];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['description'] = [
      '#type' => 'item',
      '#markup' => $this->t('Keep calm. You can install all the modules later, too.'),
    ];

    $form['install_modules'] = [
      '#type' => 'container',
    ];

    $providers = $this->optionalModulesManager->getDefinitions();

    static::sortByWeights($providers);

    foreach ($providers as $provider) {
      $instance = $this->optionalModulesManager->createInstance($provider['id']);

      $form['install_modules_' . $provider['id']] = [
        '#type' => 'checkbox',
        '#title' => $provider['label'],
        '#description' => $provider['description'] ?? '',
        '#default_value' => $provider['standardlyEnabled'] ?? 0,
      ];

      $form = $instance->buildForm($form, $form_state);
    }

    $form['#title'] = $this->t('Install & configure modules');
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save and continue'),
      '#button_type' => 'primary',
      '#submit' => ['::submitForm'],
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Get forms from build info to allow for drush overrides
    // on default form_state->getValue() that are sent.
    $build_info = $form_state->getBuildInfo();
    $install_state = $build_info['args'][0]['forms'];

    // Determine form state based off override existence.
    $install_state['form_state_values'] = $install_state['form_state_values'] ?? [];
    $install_state['form_state_values'] += $form_state->getValues();

    // Iterate over the form state values to determine modules to install.
    $values = array_filter($install_state['form_state_values']);
    $module_values = array_filter(array_keys($values), function ($key) {
      return strpos($key, 'install_modules_') !== FALSE;
    });
    $install_state['vactory_decoupled_additional_modules'] = array_map(function ($name) {
      return substr($name, strlen('install_modules_'));
    }, $module_values);

    $build_info['args'][0]['forms'] = $install_state;
    $form_state->setBuildInfo($build_info);
  }

  /**
   * Returns a sorting function to sort an array by weights.
   *
   * If an array element doesn't provide a weight, it will be set to 0.
   * If two elements have the same weight, they are sorted by label.
   *
   * @param array $array
   *   The array to be sorted.
   */
  private static function sortByWeights(array &$array) {
    uasort($array, function ($a, $b) {
      $a_weight = $a['weight'] ?? 0;
      $b_weight = $b['weight'] ?? 0;

      if ($a_weight == $b_weight) {
        return ($a['label'] > $b['label']) ? 1 : -1;
      }
      return ($a_weight > $b_weight) ? 1 : -1;
    });
  }

}
