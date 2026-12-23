<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Private files of a scripts/stack instance (Redmine #73205).
 *
 * The private directory of an instance (sites/default/private) is under the
 * web root, and nginx ignores Drupal's .htaccess: without a rule of the stack,
 * nginx served it as static files. The rule is checked on a running instance
 * by "stack up" (check_private_files) ; this test keeps the rule, its copy into
 * the ddev config and the check in place.
 *
 * @group vactory_core
 */
class StackPrivateFilesTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * Returns the directory of scripts/stack, absent from the Composer package.
   */
  private function stack(): string {
    return $this->requireRepositoryPath('scripts/stack');
  }

  /**
   * Returns the regular expression of the nginx rule.
   */
  private function rulePattern(): string {
    $conf = $this->stack() . '/templates/nginx-private-files.conf';
    $this->assertFileExists($conf);
    $text = file_get_contents($conf);
    // Server-level "if": a regex location added by the stack would lose
    // against the image location of ddev, declared before it.
    $this->assertSame(1, preg_match('/^if \(\$uri ~\* "([^"]+)"\) \{\s*return 403;\s*\}/m', $text, $m), 'Rule "if ($uri ~* ...) { return 403; }" expected.');
    return '#' . $m[1] . '#i';
  }

  /**
   * The rule refuses sites/*\/private and nothing else.
   */
  public function testRuleRefusesPrivateDirectoryOnly(): void {
    $pattern = $this->rulePattern();
    foreach ([
      '/sites/default/private',
      '/sites/default/private/',
      '/sites/default/private/file.png',
      '/sites/default/private/a/b/file.pdf',
      '/sites/other/private/file.txt',
      // macOS disk mounted in the container: case does not matter.
      '/sites/default/PRIVATE/file.pdf',
    ] as $uri) {
      $this->assertMatchesRegularExpression($pattern, $uri, $uri);
    }
    foreach ([
      '/system/files/file.pdf',
      '/sites/default/files/file.png',
      '/sites/default/files/private/file.png',
      '/sites/default/private-other/file.png',
      '/core/misc/druplicon.png',
    ] as $uri) {
      $this->assertDoesNotMatchRegularExpression($pattern, $uri, $uri);
    }
  }

  /**
   * The rule is copied into the ddev config and checked by "stack up".
   */
  public function testStackInstallsAndChecksRule(): void {
    $script = file_get_contents($this->stack() . '/stack');
    $copy = 'cp "$STACK_TPL/nginx-private-files.conf" "$d/.ddev/nginx/stack-private-files.conf"';
    $this->assertTrue(str_contains($script, $copy), 'write_ddev_config copies the rule: ' . $copy);
    $this->assertSame(1, preg_match('/^check_private_files\(\) \{/m', $script), 'Function check_private_files expected.');
    // Both paths of "stack up" (new instance, existing instance).
    $this->assertSame(2, preg_match_all('/^\s+check_private_files "\$name"$/m', $script), 'check_private_files called after each ddev start of "stack up".');
  }

}
