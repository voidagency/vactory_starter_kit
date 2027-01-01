<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Psr\Http\Message\ResponseInterface;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * OPcache reset during a deployment, as the deployment script runs it.
 *
 * The token comes from the Drush command (its standard output only), then is
 * sent over HTTP in a header: the answer comes from the PHP of the web
 * server, not from the CLI of the test. Whether OPcache is on there depends
 * on the server, so "ok", "absent" and "refused" are all accepted; each case
 * is covered by OpcacheResetRouteTest (Redmine #73647).
 *
 * @group vactory_core
 */
class OpcacheResetTest extends ExistingSiteBase {

  /**
   * Path of the route.
   */
  private const PATH = '/vactory-core/opcache-reset';

  /**
   * Header that carries the token.
   */
  private const HEADER = 'X-Vactory-Opcache-Token';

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
   * The token printed by Drush resets OPcache once, then is refused.
   */
  public function testDrushTokenResetsOnce(): void {
    $token = $this->drushToken();

    $first = $this->post($token);
    $this->assertSame(200, $first->getStatusCode());
    $this->assertStringContainsString('application/json', $first->getHeaderLine('Content-Type'));
    $body = json_decode((string) $first->getBody(), TRUE);
    $this->assertContains($body['status'] ?? NULL, ['ok', 'absent', 'refused'], (string) $first->getBody());
    // The web server names the application root it runs: real path, with
    // composer.json, that holds the Drupal root of this site.
    $release = $body['release'] ?? '';
    $this->assertSame(realpath($release), $release, (string) $first->getBody());
    $this->assertFileExists($release . '/composer.json');
    $this->assertStringStartsWith($release . '/', realpath(DRUPAL_ROOT) . '/');
    $this->assertNotCached($first);

    $second = $this->post($token);
    $this->assertSame(403, $second->getStatusCode(), 'A used token is refused, not served from a cache.');
    $this->assertSame('{"status":"denied"}', (string) $second->getBody());
    $this->assertNotCached($second);
  }

  /**
   * Wrong token, no token, GET; none is logged with its token.
   */
  public function testWrongTokenAndGet(): void {
    $since = \Drupal::time()->getCurrentTime() - 1;
    $token = $this->drushToken();
    $wrong = substr($token, 0, -1) . (str_ends_with($token, 'A') ? 'B' : 'A');
    $this->assertSame(403, $this->post($wrong)->getStatusCode());
    $this->assertSame(403, $this->post(NULL)->getStatusCode());
    $get = \Drupal::httpClient()->get($this->baseUrl . self::PATH, [
      'http_errors' => FALSE,
      'allow_redirects' => FALSE,
      'headers' => [self::HEADER => $token],
    ]);
    $this->assertSame(405, $get->getStatusCode());
    // Neither consumed the token.
    $this->assertSame(200, $this->post($token)->getStatusCode());

    if (\Drupal::moduleHandler()->moduleExists('dblog')) {
      $logged = \Drupal::database()->select('watchdog', 'w')
        ->fields('w', ['type', 'message', 'variables', 'location'])
        ->condition('timestamp', $since, '>=')
        ->execute()->fetchAll();
      $text = serialize($logged);
      $this->assertStringNotContainsString($token, $text, 'No log entry contains the token.');
      $this->assertStringNotContainsString($wrong, $text);
      $this->assertSame([], array_filter($logged, fn ($row) => $row->type === 'access denied'), 'A refusal is not logged as access denied.');
    }
  }

  /**
   * The route answers while the site is in maintenance mode.
   */
  public function testMaintenanceMode(): void {
    \Drupal::state()->set('system.maintenance_mode', TRUE);
    $front = \Drupal::httpClient()->get($this->baseUrl . '/', ['http_errors' => FALSE]);
    $this->assertSame(503, $front->getStatusCode(), 'The site is in maintenance mode.');

    $response = $this->post($this->drushToken());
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
   * Runs the Drush command, returns its standard output: the token.
   */
  private function drushToken(): string {
    $candidates = [DRUPAL_ROOT . '/vendor/bin/drush', dirname(DRUPAL_ROOT) . '/vendor/bin/drush'];
    $drush = current(array_filter($candidates, 'is_executable'));
    $this->assertNotFalse($drush, 'drush found.');
    // Standard error (Drush logs) is left out: the script reads stdout.
    exec(escapeshellarg($drush) . ' --root=' . escapeshellarg(DRUPAL_ROOT) . ' vactory-core:opcache-reset-token 2>/dev/null', $output, $code);
    $this->assertSame(0, $code);
    $this->assertCount(1, $output, 'One line.');
    $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $output[0]);
    return $output[0];
  }

  /**
   * POSTs to the route over HTTP, with the token in its header.
   */
  private function post(?string $token): ResponseInterface {
    $options = ['http_errors' => FALSE, 'allow_redirects' => FALSE];
    if ($token !== NULL) {
      $options['headers'] = [self::HEADER => $token];
    }
    return \Drupal::httpClient()->post($this->baseUrl . self::PATH, $options);
  }

  /**
   * Neither the page cache nor the dynamic page cache served the answer.
   */
  private function assertNotCached(ResponseInterface $response): void {
    $cache_control = $response->getHeaderLine('Cache-Control');
    $this->assertStringContainsString('no-store', $cache_control);
    $this->assertStringNotContainsString('public', $cache_control);
    $this->assertNotSame('HIT', $response->getHeaderLine('X-Drupal-Cache'));
    $this->assertNotSame('HIT', $response->getHeaderLine('X-Drupal-Dynamic-Cache'));
  }

}
