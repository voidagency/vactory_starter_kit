<?php

namespace Drupal\vactory_core_http_client_test;

use GuzzleHttp\ClientInterface;

/**
 * A service that needs http_client, like rate.bot_detector.
 */
class HttpConsumer {

  /**
   * Constructs an HttpConsumer.
   */
  public function __construct(
    protected ClientInterface $httpClient,
  ) {}

}
