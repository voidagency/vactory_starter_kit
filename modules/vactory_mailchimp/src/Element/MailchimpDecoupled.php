<?php

namespace Drupal\vactory_mailchimp\Element;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\FormElement;
use Drupal\Core\Utility\Error;
use Drupal\vactory_mailchimp\MailchimpCompat;

/**
 * Provide a Mailchimp form element for dynamic field.
 *
 * @FormElement("mailchimp_decoupled")
 */
class MailchimpDecoupled extends FormElement {

  /**
   * {@inheritDoc}
   */
  public function getInfo() {
    $class = get_class($this);

    return [
      '#input' => TRUE,
      '#process' => [
        [$class, 'processElement'],
      ],
      '#element_validate' => [
        [$class, 'validateElement'],
      ],
      '#theme_wrappers' => ['form_element'],
    ];
  }

  /**
   * Element process callback.
   */
  public static function processElement(array &$element, FormStateInterface $form_state, array &$complete_form) {
    $element['#tree'] = TRUE;

    $options = self::getWebforms();
    $element['id'] = [
      '#type' => 'select',
      '#required' => TRUE,
      '#title' => t('List ID'),
      '#options' => $options,
      '#default_value' => $element['#default_value']['id'] ?? '',
    ];
    if ($options === []) {
      $element['id']['#description'] = t('No Mailchimp list: check the Mailchimp settings (API key) and the logs.');
    }

    return $element;
  }

  /**
   * Form element validate callback.
   */
  public static function validateElement(&$element, FormStateInterface $form_state, &$form) {

  }

  /**
   * The mailchimp list to use in options.
   *
   * Without Mailchimp access (no API key) or when Mailchimp fails, the list
   * is empty: the dynamic field modal still opens (Redmine #72715).
   *
   * @return array
   *   The mailchimp list.
   */
  protected static function getWebforms(): array {
    $forms_options = [];
    // NULL without API access; the mailchimp module shows why.
    $mcapi = MailchimpCompat::getApiObject('MailchimpLists');
    if ($mcapi === NULL) {
      return [];
    }
    try {
      $result = $mcapi->getLists(['count' => 500]);
    }
    catch (\Exception $e) {
      Error::logException(\Drupal::logger('vactory_mailchimp'), $e, 'Mailchimp lists could not be loaded. ' . Error::DEFAULT_ERROR_MESSAGE);
      return [];
    }

    foreach ($result->lists ?? [] as $list) {
      $forms_options[$list->id] = $list->name;
    }

    return $forms_options;
  }

}
