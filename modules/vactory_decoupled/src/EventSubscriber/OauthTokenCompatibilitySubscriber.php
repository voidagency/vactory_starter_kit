<?php

namespace Drupal\vactory_decoupled\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Keeps the token endpoints as they were with simple_oauth 5.
 *
 * Simple_oauth 6 answers 415 to a JSON body on /oauth/token, and its errors
 * (league/oauth2-server 9) no longer have the "message" key that fronts may
 * display. On the token routes, a JSON body is read as a form, and an error
 * gets "message" (copy of "error_description") when it has none.
 */
class OauthTokenCompatibilitySubscriber implements EventSubscriberInterface {

  /**
   * Token routes.
   */
  private const ROUTES = ['oauth2_token.token', 'vactory_decoupled.login_token'];

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      // After routing (32), before the controller.
      KernelEvents::REQUEST => ['onRequest', 30],
      KernelEvents::RESPONSE => ['onResponse'],
    ];
  }

  /**
   * Reads a JSON body of a token request as a form.
   */
  public function onRequest(RequestEvent $event): void {
    $request = $event->getRequest();
    if (!in_array($request->attributes->get('_route'), self::ROUTES, TRUE)
      || $request->getContentTypeFormat() !== 'json') {
      return;
    }
    $body = json_decode((string) $request->getContent(), TRUE);
    if (is_array($body)) {
      $request->request->replace($body);
      $request->headers->set('Content-Type', 'application/x-www-form-urlencoded');
    }
  }

  /**
   * Adds "message" to the errors of the token routes.
   */
  public function onResponse(ResponseEvent $event): void {
    $response = $event->getResponse();
    if (!in_array($event->getRequest()->attributes->get('_route'), self::ROUTES, TRUE)
      || $response->getStatusCode() < 400) {
      return;
    }
    $data = json_decode((string) $response->getContent(), TRUE);
    if (is_array($data) && isset($data['error_description']) && !isset($data['message'])) {
      $data['message'] = $data['error_description'];
      $response->setContent(json_encode($data));
      if (!$response instanceof JsonResponse) {
        $response->headers->set('Content-Type', 'application/json');
      }
    }
  }

}
