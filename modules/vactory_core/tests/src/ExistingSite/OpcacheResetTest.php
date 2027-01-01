<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Psr\Http\Message\ResponseInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * OPcache reset during a deployment, as the deployment script runs it.
 *
 * The path comes from the Drush command (its standard output only), then is
 * requested over HTTP: the answer comes from the PHP of the web server, not
 * from the CLI of the test. Whether OPcache is on there depends on the
 * server, so "ok", "absent" and "refused" are all accepted; each case is
 * covered by OpcacheResetRouteTest (Redmine #73647).
 *
 * @group vactory_core
 */
class OpcacheResetTest extends ExistingSiteBase {

  /**
   * Maintenance mode before the test, restored afterwards.
   */
  private bool $maintenance = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->maintenance = (bool) \Drupal::state()->get('system.maintenance_mode');
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::state()->set('system.maintenance_mode', $this->maintenance);
    parent::tearDown();
  }

  /**
   * The path printed by Drush resets OPcache once, then is refused.
   */
  public function testDrushPathResetsOnce(): void {
    $path = $this->drushPath();

    $first = $this->post($path);
    $this->assertSame(200, $first->getStatusCode());
    $this->assertStringContainsString('application/json', $first->getHeaderLine('Content-Type'));
    $body = json_decode((string) $first->getBody(), TRUE);
    $this->assertContains($body['status'] ?? NULL, ['ok', 'absent', 'refused'], (string) $first->getBody());
    $this->assertNotCached($first);

    $second = $this->post($path);
    $this->assertSame(403, $second->getStatusCode(), 'A used token is refused, not served from a cache.');
    $this->assertStringNotContainsString('"status"', (string) $second->getBody());
    $this->assertNotCached($second);
  }

  /**
   * Wrong token, and GET.
   */
  public function testWrongTokenAndGet(): void {
    $path = $this->drushPath();
    $wrong = substr($path, 0, -1) . (str_ends_with($path, 'A') ? 'B' : 'A');
    $this->assertSame(403, $this->post($wrong)->getStatusCode());
    $get = \Drupal::httpClient()->get($this->baseUrl . $path, ['http_errors' => FALSE, 'allow_redirects' => FALSE]);
    $this->assertSame(405, $get->getStatusCode());
    // Neither consumed the token.
    $this->assertSame(200, $this->post($path)->getStatusCode());
  }

  /**
   * The route answers while the site is in maintenance mode.
   */
  public function testMaintenanceMode(): void {
    \Drupal::state()->set('system.maintenance_mode', TRUE);
    $front = \Drupal::httpClient()->get($this->baseUrl . '/', ['http_errors' => FALSE]);
    $this->assertSame(503, $front->getStatusCode(), 'The site is in maintenance mode.');

    $response = $this->post($this->drushPath());
    $this->assertSame(200, $response->getStatusCode());
    $this->assertArrayHasKey('status', json_decode((string) $response->getBody(), TRUE));
  }

  /**
   * The button of the Performance page needs its own permission.
   */
  public function testPerformancePageButton(): void {
    $this->drupalLogin($this->createUser(['administer site configuration']));
    $this->drupalGet('/admin/config/development/performance');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->buttonNotExists('Reset OPcache');

    $this->drupalLogin($this->createUser(['administer site configuration', 'reset opcache']));
    $this->drupalGet('/admin/config/development/performance');
    $this->submitForm([], 'Reset OPcache');
    $this->assertSession()->statusCodeEquals(200);
    $text = $this->getSession()->getPage()->getText();
    $this->assertMatchesRegularExpression('/OPcache (reset|is not enabled|reset refused)/', $text);
  }

  /**
   * Runs the Drush command, returns its standard output.
   */
  private function drushPath(): string {
    $candidates = [DRUPAL_ROOT . '/vendor/bin/drush', dirname(DRUPAL_ROOT) . '/vendor/bin/drush'];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    // Standard error (Drush logs) is left out: the script reads stdout.
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' vactory-core:opcache-reset-link 2>/dev/null', $output, $code);
    $this->assertSame(0, $code);
    $this->assertCount(1, $output, 'One line: ' . implode("\n", $output));
    $this->assertMatchesRegularExpression('#^/vactory-core/opcache-reset/[A-Za-z0-9_-]{43}$#', $output[0]);
    return $output[0];
  }

  /**
   * POSTs to a path of the site over HTTP.
   */
  private function post(string $path): ResponseInterface {
    return \Drupal::httpClient()->post($this->baseUrl . $path, ['http_errors' => FALSE, 'allow_redirects' => FALSE]);
  }

  /**
   * Neither the page cache nor the dynamic page cache served the answer.
   */
  private function assertNotCached(ResponseInterface $response): void {
    $cache_control = $response->getHeaderLine('Cache-Control');
    $this->assertMatchesRegularExpression('/no-store|no-cache/', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
    $this->assertNotSame('HIT', $response->getHeaderLine('X-Drupal-Cache'));
    $this->assertNotSame('HIT', $response->getHeaderLine('X-Drupal-Dynamic-Cache'));
  }

}
