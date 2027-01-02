<?php

namespace Drupal\Tests\vactory_decoupled_router\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Le client du front construit l'URL JSON:API depuis jsonapi.path.
 *
 * La réponse de /api/router donne le chemin relatif jsonapi.path à côté de
 * l'URL absolue jsonapi.individual (dépréciée). Le client du front (helper
 * des parcours e2e, comme vactory_next) préfixe jsonapi.path par son
 * DRUPAL_BASE_URL et n'utilise pas jsonapi.individual, même quand celui-ci
 * pointe vers un autre hôte ou est absent (Redmine #73584).
 *
 * @group vactory_decoupled_router
 */
class RouterClientJsonapiPathTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Runs the front client function with the given router response.
   *
   * @param array $router
   *   The router answer.
   * @param string $baseUrl
   *   The DRUPAL_BASE_URL of the front.
   * @param array|null $params
   *   The JSON:API query parameters.
   *
   * @return string
   *   The URL built by the front, or "ERROR: ..." when it refuses.
   */
  protected function jsonapiUrl(array $router, string $baseUrl, ?array $params = NULL): string {
    $client = $this->requireRepositoryPath('tests/e2e/lib/router-client.js');
    $script = <<<'JS'
const { jsonapiUrl } = require(process.argv[1]);
const router = JSON.parse(process.argv[2]);
const baseUrl = process.argv[3];
const params = process.argv[4] ? new URLSearchParams(JSON.parse(process.argv[4])) : undefined;
try {
  process.stdout.write(JSON.stringify({ url: jsonapiUrl(router, baseUrl, params) }));
} catch (e) {
  process.stdout.write(JSON.stringify({ error: e.message }));
}
JS;
    $command = sprintf(
      'node -e %s %s %s %s %s',
      escapeshellarg($script),
      escapeshellarg($client),
      escapeshellarg(json_encode($router)),
      escapeshellarg($baseUrl),
      escapeshellarg($params === NULL ? '' : json_encode($params))
    );
    $output = shell_exec($command);
    $this->assertIsString($output, 'node runs the front client.');
    $result = json_decode($output, TRUE);
    $this->assertIsArray($result, $output);
    return isset($result['error']) ? 'ERROR: ' . $result['error'] : $result['url'];
  }

  /**
   * The front prefixes jsonapi.path and ignores jsonapi.individual.
   */
  public function testBuildsUrlFromRelativePathAndIgnoresIndividual(): void {
    $router = [
      'jsonapi' => [
        'individual' => 'http://internal.example.org/en/api/node/vactory_page/uuid',
        'path' => '/en/api/node/vactory_page/uuid',
        'resourceName' => 'node--vactory_page',
      ],
    ];
    $this->assertSame(
      'https://back.example.com/en/api/node/vactory_page/uuid?include=field_vactory_paragraphs',
      $this->jsonapiUrl($router, 'https://back.example.com', ['include' => 'field_vactory_paragraphs'])
    );
  }

  /**
   * The front works without jsonapi.individual.
   */
  public function testWorksWithoutIndividual(): void {
    $router = ['jsonapi' => ['path' => '/en/api/node/vactory_page/uuid']];
    $this->assertSame(
      'https://back.example.com/en/api/node/vactory_page/uuid',
      $this->jsonapiUrl($router, 'https://back.example.com')
    );
  }

  /**
   * The query of an error page (routerStatus) is kept.
   */
  public function testKeepsQueryOfErrorPage(): void {
    $router = ['jsonapi' => ['path' => '/en/api/node/vactory_page/uuid?routerStatus=404']];
    $this->assertSame(
      'https://back.example.com/en/api/node/vactory_page/uuid?routerStatus=404&include=field_vactory_paragraphs',
      $this->jsonapiUrl($router, 'https://back.example.com', ['include' => 'field_vactory_paragraphs'])
    );
  }

  /**
   * A missing or absolute jsonapi.path is refused.
   */
  public function testRefusesMissingOrAbsolutePath(): void {
    $this->assertStringStartsWith('ERROR:', $this->jsonapiUrl(['jsonapi' => []], 'https://back.example.com'));
    $this->assertStringStartsWith('ERROR:', $this->jsonapiUrl(['jsonapi' => ['path' => 'https://internal.example.org/en/api/node/vactory_page/uuid']], 'https://back.example.com'));
  }

}
