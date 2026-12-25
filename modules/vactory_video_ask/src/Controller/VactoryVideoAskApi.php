<?php

namespace Drupal\vactory_video_ask\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\user\UserInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Saves the video ask answers of the current account.
 *
 * The route requires a logged-in account. The body must be a JSON object or
 * list, at most MAX_BYTES long (Redmine #73382).
 */
class VactoryVideoAskApi extends ControllerBase {

  /**
   * Largest accepted body, in bytes.
   *
   * The front sends, per screen of the questionnaire, the screen id and the
   * id or label of the chosen answers ({"<screen>": ["<answer>"]}): under
   * 1 KB for a usual questionnaire. The answers are copied into each OAuth
   * token of the account (claim profile.videoask, see
   * vactory_video_ask_simple_oauth_private_claims_alter()): base64 adds a
   * third and the token carries its other claims and signature. With 4 KB of
   * answers, the token of the test is 6.3 KB, close to 8 KB, the default
   * header buffer of nginx (Node: 16 KB), before the claims a site adds.
   * 3 KB leaves about 3 KB for them. The limit applies to the body and
   * to the answers as encoded in the token (escaped slashes and unicode).
   */
  public const MAX_BYTES = 3072;

  /**
   * Saves the answers sent by the front on the current account.
   */
  public function postResult(Request $request) {
    $account = $this->currentUser();
    // Announced size first: a larger body is not read.
    if ((int) $request->headers->get('Content-Length') > self::MAX_BYTES) {
      return $this->tooLarge();
    }
    $content = (string) $request->getContent();
    if (strlen($content) > self::MAX_BYTES) {
      return $this->tooLarge();
    }

    $data = json_decode($content);
    if ((!is_object($data) && !is_array($data)) || empty((array) $data)) {
      return new JsonResponse([
        'message' => 'Invalid data',
        'id' => $account->id(),
      ], 400);
    }
    // Size of the claim of the token, encoded with the default flags.
    if (strlen((string) json_encode($data)) > self::MAX_BYTES) {
      return $this->tooLarge();
    }

    $user = $this->entityTypeManager()->getStorage('user')->load($account->id());
    if (!$user instanceof UserInterface || $user->isAnonymous()) {
      return new JsonResponse(['message' => 'Access denied'], 403);
    }
    $user->set('field_video_ask', $content);
    $user->save();
    return new JsonResponse([
      'message' => 'Data saved successfully',
      'id' => $account->id(),
    ]);
  }

  /**
   * Response to a body over MAX_BYTES.
   */
  protected function tooLarge(): JsonResponse {
    return new JsonResponse([
      'message' => 'Data too large',
      'id' => $this->currentUser()->id(),
    ], 413);
  }

}
