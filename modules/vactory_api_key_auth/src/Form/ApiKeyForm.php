<?php

namespace Drupal\vactory_api_key_auth\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\user\Entity\User;

/**
 * Form to create or edit an API key.
 */
class ApiKeyForm extends EntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);

    $api_key = $this->entity;

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Machine Name'),
      '#maxlength' => 255,
      '#default_value' => $api_key->label(),
      '#description' => $this->t("Machine Name for the API Key."),
      '#required' => TRUE,
    ];

    // Only a fingerprint of the key is stored: the key is shown once, when
    // it is created, and never again (Redmine #71760).
    $form['key'] = [
      '#type' => 'textfield',
      '#title' => $this->t('API Key'),
      '#maxlength' => 42,
      '#default_value' => $api_key->isNew() ? bin2hex(random_bytes(16)) : '',
      '#description' => $api_key->isNew()
        ? $this->t('The generated API Key for an user. Copy it now: only its fingerprint is stored, the key cannot be shown again.')
        : $this->t('Leave empty to keep the current key. To replace it, enter a new key and copy it before saving: it cannot be shown again.'),
      '#required' => $api_key->isNew(),
    ];

    $form['user_uuid'] = [
      '#type' => 'entity_autocomplete',
      '#title' => t('User'),
      '#target_type' => 'user',
      '#validate_reference' => FALSE,
      '#maxlength' => 60,
      '#description' => $this->t("Please select the user who gets authenticated with that API Key."),
      '#default_value' => (!empty($api_key->user_uuid)) ? User::load($api_key->user_uuid) : NULL,
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $api_key->id(),
      '#machine_name' => [
        'exists' => '\Drupal\vactory_api_key_auth\Entity\ApiKey::load',
      ],
      '#disabled' => !$api_key->isNew(),
    ];

    /* You will need additional form elements for your custom properties. */

    return $form;
  }

  /**
   * Shortest key accepted from the form: the generated key has 32 characters.
   */
  public const MIN_KEY_LENGTH = 32;

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    // Only an unsalted fingerprint is stored, and it may end up in an export:
    // a short key could be found back from it (Redmine #71760).
    // The key is saved as typed less surrounding spaces, which an HTTP header
    // cannot carry.
    $key = trim((string) $form_state->getValue('key'));
    $form_state->setValue('key', $key);
    if ($key !== '' && mb_strlen($key) < static::MIN_KEY_LENGTH) {
      $form_state->setErrorByName('key', $this->t('The API key must have at least @count characters.', ['@count' => static::MIN_KEY_LENGTH]));
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function copyFormValuesToEntity(EntityInterface $entity, array $form, FormStateInterface $form_state) {
    $stored = $entity->key ?? NULL;
    parent::copyFormValuesToEntity($entity, $form, $form_state);
    // An empty field on an existing key keeps the stored fingerprint.
    if (!$entity->isNew() && trim((string) $form_state->getValue('key')) === '') {
      $entity->key = $stored;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $api_key = $this->entity;
    $status = $api_key->save();

    switch ($status) {
      case SAVED_NEW:
        $this->messenger()->addStatus($this->t('Created the %label API Key.', [
          '%label' => $api_key->label(),
        ]));
        break;

      default:
        $this->messenger()->addStatus($this->t('Saved the %label API Key.', [
          '%label' => $api_key->label(),
        ]));
    }

    $form_state->setRedirectUrl($api_key->toUrl('collection'));
  }

  /**
   * Helper function to get user entity options for select widget.
   *
   * @parameter String $machine_name
   *   user name
   *
   * @return array
   *   Select options for form
   */
  public function getUser() {
    $options = [];

    $options_source = \Drupal::entityTypeManager()->getStorage('user')->loadMultiple();

    foreach ($options_source as $item) {
      $key = $item->uuid->value;
      $value = $item->name->value;
      $options[$key] = $value;
    }
    return $options;
  }

}
