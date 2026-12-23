<?php

namespace Drupal\Tests\vactory_core\Functional\OEmbed;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Cache\NullBackend;
use Drupal\media\OEmbed\ProviderRepositoryInterface;
use Drupal\media\OEmbed\ResourceFetcher;
use GuzzleHttp\Client;
use PHPUnit\Framework\AssertionFailedError;

/**
 * OEmbed resource read from a JSON file, never from the provider.
 *
 * Only YouTube URLs are served: any other resource URL fails the test.
 *
 * @see \Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase::mockOembed()
 */
class FixtureResourceFetcher extends ResourceFetcher {

  /**
   * Constructs a FixtureResourceFetcher.
   *
   * @param \Drupal\media\OEmbed\ProviderRepositoryInterface $providers
   *   The providers of the resource.
   * @param string $file
   *   Path of the JSON file holding the oEmbed resource.
   */
  public function __construct(
    ProviderRepositoryInterface $providers,
    protected string $file,
  ) {
    // The HTTP client is never used: fetchResource() reads the file.
    parent::__construct(new Client(), $providers, new NullBackend('oembed'));
  }

  /**
   * {@inheritdoc}
   */
  public function fetchResource($url) {
    if (!str_starts_with($url, 'https://www.youtube.com/oembed?')) {
      throw new AssertionFailedError("No oEmbed fixture for $url: only YouTube videos are mocked.");
    }
    return $this->createResource(Json::decode(file_get_contents($this->file)), $url);
  }

}
