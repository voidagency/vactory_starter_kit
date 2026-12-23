<?php

namespace Drupal\vactory_login_token\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\vactory_login_token\Controller\TokenGenerateController;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Class Config Form Generation En Masse.
 */
class ConfigFormGenerationEnMasse extends FormBase {

  /**
   * Variable token generator.
   *
   * @var TokenGenerator
   */
  private $tokenGenerator;

  /**
   * Construct of The Classe.
   */
  public function __construct(TokenGenerateController $tokenGenerator) {
    $this->tokenGenerator = $tokenGenerator;
  }

  /**
   * Function Create().
   */
  public static function create(ContainerInterface $container) {
    $tokenGenerator = $container->get('vactory_login_token.token_generator');
    return new static($tokenGenerator);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'token_login_generation_en_masse_form';
  }

  /**
   * {@inheritdoc}
   *
   * A link is shown only when it is generated (Redmine #71850): links made in
   * bulk could be read by no one, and would replace links already sent. The
   * page generates nothing anymore; it is removed in 3.5.0.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['deprecated'] = [
      '#type' => 'item',
      '#markup' => $this->t('Bulk generation is no longer available: a login link is shown only when it is generated. Generate links one by one with the "Generate Token" operation of the account list.'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
  }

}
