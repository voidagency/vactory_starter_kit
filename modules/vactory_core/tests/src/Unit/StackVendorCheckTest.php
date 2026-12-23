<?php

namespace Drupal\Tests\vactory_core\Unit;

use Composer\Semver\Semver;
use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Check of the Drupal source vendor/ by scripts/stack (Redmine #72198).
 *
 * The stack copies vendor/ from the Drupal source project. The check, run by
 * "stack up" and "stack baseline" before any copy, stops on a blocking
 * package out of the constraints of the profile (simple_oauth), and only
 * reports the others.
 *
 * @group vactory_core
 */
class StackVendorCheckTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Temporary source project.
   */
  private string $source;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->source = sys_get_temp_dir() . '/vsk-vendor-check-' . bin2hex(random_bytes(4));
    mkdir($this->source . '/vendor/composer', 0777, TRUE);
    // The real class loader, which has composer/semver.
    $autoload = (new \ReflectionClass(Semver::class))->getFileName();
    file_put_contents($this->source . '/vendor/autoload.php', "<?php\nrequire " . var_export(dirname($autoload, 4) . '/autoload.php', TRUE) . ";\n");
    file_put_contents($this->source . '/composer.json', json_encode([
      'require' => [
        'php' => '>=8.3',
        'drupal/simple_oauth' => '^6.1.5',
        'drupal/captcha' => '^2.0.11',
        'enshrined/svg-sanitize' => '^1.1',
        'drupal/google_news_sitemap' => '1.0.x-dev#1647c3f6aa20e390a5df68fd57c11bac1557c147',
      ],
    ]));
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    foreach (['vendor/composer/installed.json', 'vendor/autoload.php', 'composer.json'] as $file) {
      @unlink($this->source . '/' . $file);
    }
    @rmdir($this->source . '/vendor/composer');
    @rmdir($this->source . '/vendor');
    @rmdir($this->source);
    parent::tearDown();
  }

  /**
   * A source in simple_oauth 5 is refused, the package is named.
   */
  public function testBlockingPackageOutOfConstraint(): void {
    [$code, $lines] = $this->check([
      'drupal/simple_oauth' => '5.2.5.0',
      'drupal/captcha' => '2.0.11.0',
      'enshrined/svg-sanitize' => '1.1.0.0',
      'drupal/google_news_sitemap' => 'dev-1.0.x',
    ]);
    $this->assertSame(1, $code);
    $this->assertSame(['BLOCKING drupal/simple_oauth ^6.1.5 : installé 5.2.5.0'], $lines);
  }

  /**
   * Other packages out of constraint or missing only warn.
   */
  public function testOtherPackagesOnlyWarn(): void {
    [$code, $lines] = $this->check([
      'drupal/simple_oauth' => '6.1.5.0',
      'drupal/captcha' => '2.0.10.0',
      'drupal/google_news_sitemap' => 'dev-1.0.x',
    ]);
    $this->assertSame(0, $code);
    $this->assertSame([
      'drupal/captcha ^2.0.11 : installé 2.0.10.0',
      'enshrined/svg-sanitize ^1.1 : absent',
    ], $lines);
  }

  /**
   * A source that follows the profile passes silently.
   */
  public function testSourceUpToDate(): void {
    [$code, $lines] = $this->check([
      'drupal/simple_oauth' => '6.2.0.0',
      'drupal/captcha' => '2.0.11.0',
      'enshrined/svg-sanitize' => '1.1.0.0',
      'drupal/google_news_sitemap' => 'dev-1.0.x',
    ]);
    $this->assertSame([0, []], [$code, $lines]);
  }

  /**
   * Runs the check of scripts/stack on the source with these versions.
   */
  private function check(array $versions): array {
    $packages = [];
    foreach ($versions as $name => $version) {
      $packages[] = ['name' => $name, 'version' => $version, 'version_normalized' => $version];
    }
    file_put_contents($this->source . '/vendor/composer/installed.json', json_encode(['packages' => $packages]));
    $script = $this->requireRepositoryPath('scripts/stack/lib/vendor_check.php');
    exec(sprintf('%s -d display_startup_errors=0 %s %s %s drupal/simple_oauth 2>/dev/null', escapeshellarg(PHP_BINARY), escapeshellarg($script), escapeshellarg($this->source . '/composer.json'), escapeshellarg($this->source)), $lines, $code);
    return [$code, $lines];
  }

}
