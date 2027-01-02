<?php

namespace Drupal\vactory_decoupled_frontend_redirect_test\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Render\HtmlResponse;

/**
 * Answers an HTML page that is not a page of the back office.
 */
class FrontPageController extends ControllerBase {

  /**
   * Returns an HTML page.
   */
  public function page(): HtmlResponse {
    return new HtmlResponse('<html><body>Front page</body></html>');
  }

}
