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
   * The front sends one answer per screen of the questionnaire: a few hundred
   * bytes to a few kilobytes. 64 KB (the size of a MySQL TEXT column) leaves a
   * wide margin while keeping the field of each account bounded.
   */
  public const MAX_BYTES = 65536;

  /**
   * Saves the answers sent by the front on the current account.
   */
  public function postResult(Request $request) {
    $account = $this->currentUser();
    $content = (string) $request->getContent();
    if (strlen($content) > self::MAX_BYTES) {
      return new JsonResponse([
        'message' => 'Data too large',
        'id' => $account->id(),
      ], 413);
    }

    $data = json_decode($content, TRUE);
    if (!is_array($data) || empty($data)) {
      return new JsonResponse([
        'message' => 'Invalid data',
        'id' => $account->id(),
      ], 400);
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

}
