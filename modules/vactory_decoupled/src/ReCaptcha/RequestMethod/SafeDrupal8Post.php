<?php

namespace Drupal\vactory_decoupled\ReCaptcha\RequestMethod;

use Drupal\recaptcha\ReCaptcha\RequestMethod\Drupal8Post;
use GuzzleHttp\Exception\GuzzleException;
use ReCaptcha\ReCaptcha;
use ReCaptcha\RequestParameters;

/**
 * Sends the verification request, catching network errors.
 *
 * The contrib request method lets a network error (service unreachable, DNS
 * failure, timeout) escape as an exception: the request ends in a 500 without
 * any message for the user. A network error is reported as the
 * connection-failed error code of the reCAPTCHA library, which the callers
 * already reject and log. Redmine #73596.
 */
class SafeDrupal8Post extends Drupal8Post {

  /**
   * {@inheritdoc}
   *
   * @param \ReCaptcha\RequestParameters $params
   *   Request parameters.
   */
  public function submit(RequestParameters $params): string {
    try {
      return parent::submit($params);
    }
    catch (GuzzleException $e) {
      return '{"success": false, "error-codes": ["' . ReCaptcha::E_CONNECTION_FAILED . '"]}';
    }
  }

}
