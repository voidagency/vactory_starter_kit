<?php

namespace Drupal\vactory_core;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Http\ClientFactory;
use GuzzleHttp\HandlerStack;
use Psr\Http\Message\RequestInterface;

/**
 * Helper class to construct a HTTP client with Vactory specific config.
 *
 * The SSL verification setting is read when a request is sent, not when the
 * client is built: building the http_client service must not read overridden
 * configuration, as a configuration override may need services that depend
 * on http_client themselves (circular reference, Redmine #72270).
 */
class VactoryClientFactory extends ClientFactory {

  /**
   * Client factory (original service).
   *
   * @var \Drupal\Core\Http\ClientFactory
   */
  protected ClientFactory $clientFactory;

  /**
   * Config factory service.
   *
   * @var \Drupal\Core\Config\ConfigFactoryInterface
   */
  protected $configFactory;

  /**
   * Constructs a new ClientFactory instance.
   */
  public function __construct(ClientFactory $clientFactory, HandlerStack $stack, ConfigFactoryInterface $configFactory) {
    $this->clientFactory = $clientFactory;
    $this->configFactory = $configFactory;
    parent::__construct(
      $stack
    );
  }

  /**
   * Constructs a new client object from some configuration.
   *
   * SSL verification stays on unless it has been explicitly disabled in the
   * Vactory settings. A "verify" option passed by the caller, to this method
   * or to the request, wins.
   *
   * @param array $config
   *   The config for the client.
   *
   * @return \GuzzleHttp\Client
   *   The HTTP client.
   */
  public function fromOptions(array $config = []) {
    if (array_key_exists('verify', $config)) {
      return $this->clientFactory->fromOptions($config);
    }
    // The client's own handler is wrapped, so that the shared handler stack
    // is not changed and the client handler can still receive middlewares.
    $stack = new HandlerStack($config['handler'] ?? $this->stack);
    $config['handler'] = $stack;
    $client = $this->clientFactory->fromOptions($config);
    $stack->push($this->sslVerificationMiddleware($client->getConfig('verify')), 'vactory_core_ssl_verification');
    return $client;
  }

  /**
   * Builds the middleware that applies the SSL verification setting.
   *
   * @param mixed $client_verify
   *   The "verify" option of the client: a request that keeps it gets the
   *   setting, a request that sets its own "verify" option keeps it.
   *
   * @return callable
   *   The Guzzle middleware.
   */
  protected function sslVerificationMiddleware($client_verify): callable {
    return function (callable $handler) use ($client_verify): callable {
      return function (RequestInterface $request, array $options) use ($handler, $client_verify) {
        if (($options['verify'] ?? $client_verify) === $client_verify && $this->isSslVerificationDisabled()) {
          $options['verify'] = FALSE;
        }
        return $handler($request, $options);
      };
    };
  }

  /**
   * Tells whether SSL verification has been explicitly disabled.
   *
   * Read with configuration overrides, settings.php included.
   *
   * @return bool
   *   TRUE if http_client_ssl_verification is set and empty.
   */
  protected function isSslVerificationDisabled(): bool {
    $ssl_verification = $this->configFactory->get('vactory_core.global_config')->get('http_client_ssl_verification');
    return $ssl_verification !== NULL && !$ssl_verification;
  }

}
