<?php

namespace Drupal\Tests\vactory_core\Functional\OEmbed;

use Drupal\Component\Serialization\Json;
use Drupal\media\OEmbed\Provider;
use Drupal\media\OEmbed\ProviderRepositoryInterface;

/**
 * OEmbed providers read from a JSON file, never from oembed.com.
 *
 * The file has the format of https://oembed.com/providers.json.
 *
 * @see \Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase::mockOembed()
 */
class FixtureProviderRepository implements ProviderRepositoryInterface {

  /**
   * Providers keyed by name.
   *
   * @var \Drupal\media\OEmbed\Provider[]
   */
  protected array $providers = [];

  /**
   * Constructs a FixtureProviderRepository.
   *
   * @param string $file
   *   Path of the JSON file listing the providers.
   */
  public function __construct(string $file) {
    foreach (Json::decode(file_get_contents($file)) as $info) {
      $provider = new Provider(
        $info['provider_name'],
        $info['provider_url'],
        $info['endpoints']
      );
      $this->providers[$provider->getName()] = $provider;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function getAll() {
    return $this->providers;
  }

  /**
   * {@inheritdoc}
   */
  public function get($provider_name) {
    if (!isset($this->providers[$provider_name])) {
      throw new \InvalidArgumentException("Unknown provider '$provider_name'");
    }
    return $this->providers[$provider_name];
  }

}
