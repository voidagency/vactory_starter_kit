<?php

namespace Drupal\vactory_core_http_client_test;

use GuzzleHttp\Promise\Create;
use GuzzleHttp\Psr7\Response;
use Psr\Http\Message\RequestInterface;

/**
 * Records the options of each request and answers it without the network.
 */
class RecordingMiddleware {

  /**
   * Options of the requests seen, in order.
   *
   * @var array
   */
  public array $options = [];

  /**
   * Returns the middleware.
   */
  public function __invoke(): callable {
    return function (): callable {
      return function (RequestInterface $request, array $options) {
        $this->options[] = $options;
        return Create::promiseFor(new Response(200));
      };
    };
  }

}
