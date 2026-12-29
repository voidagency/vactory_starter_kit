<?php

namespace Drupal\Tests\vactory_decoupled_router\ExistingSite;

use Drupal\Core\Url;
use Drupal\pathauto\PathautoState;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The cached answer of /api/router keeps the host of each request.
 *
 * The answer has an absolute URL (jsonapi.individual). A front can call the
 * back by several hosts (public domain, internal address): an answer cached
 * for one host is not served to another one (Redmine #72868).
 *
 * @group vactory_decoupled_router
 */
class PathTranslatorHostCacheTest extends ExistingSiteBase {

  /**
   * Two hosts of the same site, both accepted by the trusted host patterns.
   */
  private const HOSTS = ['localhost', '127.0.0.1'];

  /**
   * Requests the router with the given Host header.
   *
   * @return array
   *   The decoded JSON, and the cache that served it: "page", "dynamic" or
   *   NULL.
   */
  private function translateWithHost(string $host, string $path): array {
    $url = Url::fromRoute('vactory_decoupled_router.path_translation', [], [
      'query' => ['path' => $path],
      'language' => \Drupal::languageManager()->getLanguage('en'),
    ])->toString();
    $port = parse_url($this->baseUrl, PHP_URL_PORT);
    $response = \Drupal::httpClient()->get($this->baseUrl . $url, [
      'headers' => ['Host' => $host . ($port ? ':' . $port : '')],
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
    ]);
    $this->assertSame(200, $response->getStatusCode(), "The router answers for the host $host.");
    $data = json_decode((string) $response->getBody(), TRUE);
    $this->assertIsArray($data, 'The router answers JSON.');
    $cache = match ('HIT') {
      $response->getHeaderLine('X-Drupal-Cache') => 'page',
      $response->getHeaderLine('X-Drupal-Dynamic-Cache') => 'dynamic',
      default => NULL,
    };
    return [$data, $cache];
  }

  /**
   * Same path by two hosts, in both orders: each answer has its own host.
   */
  public function testIndividualUrlKeepsTheHostOfTheRequest(): void {
    $alias = '/pt-host-' . strtolower($this->randomMachineName(10));
    $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Router host ' . $this->randomMachineName(8),
      'status' => 1,
      'moderation_state' => 'published',
      'langcode' => 'en',
      'path' => ['alias' => $alias, 'pathauto' => PathautoState::SKIP],
    ]);

    foreach ([self::HOSTS, array_reverse(self::HOSTS)] as $order) {
      // A fresh cache for each order: the first host fills it.
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['node_list']);
      foreach ($order as $host) {
        [$data] = $this->translateWithHost($host, $alias);
        $this->assertSame(200, $data['status']);
        $this->assertSame($host, parse_url($data['jsonapi']['individual'], PHP_URL_HOST), sprintf('Host of the JSON:API URL, requested by %s after %s.', $host, implode(', ', $order)));
      }
    }

    // Each host keeps its own cached answer.
    foreach (self::HOSTS as $host) {
      [$data, $cache] = $this->translateWithHost($host, $alias);
      $this->assertSame($host, parse_url($data['jsonapi']['individual'], PHP_URL_HOST));
      $this->assertNotNull($cache, "Served by a cache for $host.");
    }
  }

}
