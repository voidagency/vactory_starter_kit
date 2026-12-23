<?php

namespace Drupal\Tests\vactory_login_token\Traits;

use Drupal\Core\Form\FormState;
use Drupal\user\Entity\User;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Opens a login link as a visitor does, through the HTTP kernel.
 *
 * The link shows a confirmation page; its button logs in (Redmine #71850).
 */
trait LoginLinkTrait {

  /**
   * Opens the link (GET) as an anonymous visitor.
   */
  protected function getLink(int|string $id, string $token): Response {
    $this->setCurrentUser(User::getAnonymousUser());
    return $this->container->get('http_kernel')->handle(Request::create("/tokengenerate/login/$id/$token"));
  }

  /**
   * Presses the button of the confirmation page (POST).
   *
   * @param int|string $id
   *   Account id of the link.
   * @param string $token
   *   Token of the link.
   * @param string $page
   *   HTML of the confirmation page, whose form is sent.
   * @param string|null $form_token
   *   Form token to send instead of the page's one.
   */
  protected function pressButton(int|string $id, string $token, string $page, ?string $form_token = NULL): Response {
    $fields = [];
    foreach (['form_build_id', 'form_token', 'form_id'] as $name) {
      if (preg_match('/name="' . $name . '" value="([^"]*)"/', $page, $match)) {
        $fields[$name] = html_entity_decode($match[1]);
      }
    }
    if ($form_token !== NULL) {
      $fields['form_token'] = $form_token;
    }
    $fields['form_id'] ??= 'vactory_login_token_confirm';
    $fields['op'] = 'Log in';
    // On a site each request runs in its own PHP process; here, a form error of
    // a previous request would stay in a static property of the form state.
    (new FormState())->clearErrors();
    $request = Request::create("/tokengenerate/login/$id/$token", 'POST', $fields);
    return $this->container->get('http_kernel')->handle($request);
  }

}
