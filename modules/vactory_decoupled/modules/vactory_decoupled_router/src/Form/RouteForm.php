<?php

namespace Drupal\vactory_decoupled_router\Form;

use Drupal\Core\Entity\EntityForm;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\ParamConverter\ParamNotConvertedException;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Matcher\UrlMatcherInterface;
use Symfony\Component\Routing\Route;

/**
 * Form handler for the Route add and edit forms.
 */
class RouteForm extends EntityForm {

  /**
   * The router, without access checks.
   *
   * @var \Symfony\Component\Routing\Matcher\UrlMatcherInterface
   */
  protected $router;

  /**
   * Constructs an RouteForm object.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entityTypeManager.
   * @param \Symfony\Component\Routing\Matcher\UrlMatcherInterface|null $router
   *   The router, without access checks.
   */
  public function __construct(EntityTypeManagerInterface $entityTypeManager, ?UrlMatcherInterface $router = NULL) {
    $this->entityTypeManager = $entityTypeManager;
    $this->router = $router ?? \Drupal::service('router.no_access_checks');
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager'),
      $container->get('router.no_access_checks')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $form = parent::form($form, $form_state);

    $route = $this->entity;

    $form['label'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Label'),
      '#maxlength' => 255,
      '#default_value' => $route->label(),
      '#description' => $this->t("Label for the Route."),
      '#required' => TRUE,
    ];

    $form['id'] = [
      '#type' => 'machine_name',
      '#default_value' => $route->id(),
      '#machine_name' => [
        'exists' => [$this, 'exist'],
      ],
      '#disabled' => !$route->isNew(),
    ];

    $form['path'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Path'),
      '#maxlength' => 255,
      '#default_value' => $route->getPath(),
      '#description' => $this->t("Specify the existing path you wish to alias. For example: /node/28."),
      '#required' => TRUE,
    ];

    $form['alias'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Alias'),
      '#maxlength' => 255,
      '#default_value' => $route->getAlias(),
      '#description' => $this->t('Specify an alternative path by which the path can be accessed. For example "/fr/account/login" or use a pattern "/fr/store-locator/{category}/{city}".'),
      '#required' => TRUE,
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * The path is the one the router resolves; the alias is the pattern the
   * router matches the requested paths against (Redmine #71457).
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    parent::validateForm($form, $form_state);
    $path = (string) $form_state->getValue('path');
    if (!str_starts_with($path, '/')) {
      $form_state->setErrorByName('path', $this->t('The path has to start with a slash.'));
    }
    elseif (!$this->isRoutedPath($path)) {
      $form_state->setErrorByName('path', $this->t('The path %path is not a path of the site.', ['%path' => $path]));
    }
    $alias = (string) $form_state->getValue('alias');
    if (!str_starts_with($alias, '/')) {
      $form_state->setErrorByName('alias', $this->t('The alias has to start with a slash.'));
    }
    elseif (!$this->isValidPattern($alias)) {
      $form_state->setErrorByName('alias', $this->t('The alias %alias is not a valid pattern: name its parameters with letters, digits and underscores, starting with a letter, like {city}.', ['%alias' => $alias]));
    }
  }

  /**
   * Whether the router resolves the path.
   */
  protected function isRoutedPath(string $path): bool {
    try {
      $this->router->match($path);
      return TRUE;
    }
    catch (RoutingException | ParamNotConvertedException $e) {
      return FALSE;
    }
  }

  /**
   * Whether the alias compiles as a pattern of the router.
   */
  protected function isValidPattern(string $alias): bool {
    try {
      (new Route($alias))->compile();
      return TRUE;
    }
    catch (\LogicException | \InvalidArgumentException $e) {
      return FALSE;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state) {
    $route = $this->entity;
    $status = $route->save();

    if ($status === SAVED_NEW) {
      $this->messenger()->addMessage($this->t('The %label Route created.', [
        '%label' => $route->label(),
      ]));
    }
    else {
      $this->messenger()->addMessage($this->t('The %label Route updated.', [
        '%label' => $route->label(),
      ]));
    }

    $form_state->setRedirect('entity.vactory_route.collection');
    return $status;
  }

  /**
   * Helper function to check whether an Route configuration entity exists.
   */
  public function exist($id) {
    $entity = $this->entityTypeManager->getStorage('vactory_route')
      ->getQuery()
      ->condition('id', $id)
      ->accessCheck(FALSE)
      ->execute();
    return (bool) $entity;
  }

}
