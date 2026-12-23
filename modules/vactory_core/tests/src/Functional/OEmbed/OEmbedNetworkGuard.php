<?php

namespace Drupal\Tests\vactory_core\Functional\OEmbed;

use Drupal\media\OEmbed\ProviderRepositoryInterface;
use Drupal\media\OEmbed\ResourceFetcherInterface;
use PHPUnit\Framework\AssertionFailedError;

/**
 * Fails a test that would call oembed.com or an oEmbed provider.
 *
 * Replaces the oEmbed provider repository and resource fetcher in the test
 * process until the test calls mockOembed() (Redmine #72336).
 *
 * @see \Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase::mockOembed()
 */
class OEmbedNetworkGuard implements ProviderRepositoryInterface, ResourceFetcherInterface {

  /**
   * {@inheritdoc}
   */
  public function getAll() {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function get($provider_name) {
    $this->fail();
  }

  /**
   * {@inheritdoc}
   */
  public function fetchResource($url) {
    $this->fail();
  }

  /**
   * Fails the running test.
   */
  protected function fail(): never {
    throw new AssertionFailedError('This test calls oEmbed (oembed.com, then the provider): call $this->mockOembed() before creating a remote media, tests must not depend on the network (Redmine #72336).');
  }

}
