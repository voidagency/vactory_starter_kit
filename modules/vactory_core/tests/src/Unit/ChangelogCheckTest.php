<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\Tests\vactory_core\Traits\RequiresRepositoryFilesTrait;

/**
 * Check of CHANGELOG.md run by the "pr-checks" pipeline (Redmine #72773).
 *
 * The script scripts/ci/changelog-check.sh is run as the pipeline runs it,
 * on a CHANGELOG written for each case, outside any git repository (no tag:
 * the date of the latest release is compared with the day, as on a release
 * PR).
 *
 * @group vactory_core
 */
class ChangelogCheckTest extends UnitTestCase {

  use RequiresRepositoryFilesTrait;

  /**
   * A well-formed CHANGELOG passes.
   */
  public function testWellFormed(): void {
    [$code] = $this->check("## [Non publié]\n\n### Sécurité\n- `vactory_x` : a (Redmine #1).\n\n### Interne\n- b.\n\n## [3.4.2] - 2026-12-23\n\n### Correctifs\n- c.\n");
    $this->assertSame(0, $code);
  }

  /**
   * Rubrics out of order, empty or unknown are reported.
   */
  public function testRubrics(): void {
    [$code, $out] = $this->check("## [Non publié]\n\n### Interne\n- a.\n\n### Correctifs\n- b.\n\n### Ajouts\n\n### Divers\n- c.\n");
    $this->assertSame(1, $code);
    $this->assertStringContainsString('rubric "Correctifs" out of order', $out);
    $this->assertStringContainsString('empty rubric "Ajouts"', $out);
    $this->assertStringContainsString('unknown rubric "Divers"', $out);
  }

  /**
   * A Redmine URL is reported, "Redmine #n" is expected.
   */
  public function testRedmineUrl(): void {
    [$code, $out] = $this->check("## [Non publié]\n\n### Correctifs\n- a (https://redmine.example.com/issues/123).\n");
    $this->assertSame(1, $code);
    $this->assertStringContainsString('Redmine URL instead of "Redmine #n", line 4', $out);
  }

  /**
   * Release PR: the date of the new section must be the day of the tag.
   */
  public function testReleaseDate(): void {
    [$code, $out] = $this->check("## [Non publié]\n\n## [3.4.2] - 2026-12-20\n\n### Correctifs\n- a.\n");
    $this->assertSame(1, $code);
    $this->assertStringContainsString('[3.4.2]: no tag 3.4.2 yet (release PR): date 2026-12-20, expected today 2026-12-23', $out);
  }

  /**
   * Runs the check on this CHANGELOG, on 2026-12-23.
   *
   * @return array
   *   Exit code and output.
   */
  private function check(string $changelog): array {
    $script = $this->requireRepositoryPath('scripts/ci/changelog-check.sh');
    $dir = sys_get_temp_dir() . '/vsk-changelog-' . bin2hex(random_bytes(4));
    mkdir($dir);
    file_put_contents($dir . '/CHANGELOG.md', $changelog);
    $command = sprintf('cd %s && TODAY=2026-12-23 GIT_CEILING_DIRECTORIES=%s bash %s CHANGELOG.md 2>&1', escapeshellarg($dir), escapeshellarg(dirname($dir)), escapeshellarg($script));
    exec($command, $lines, $code);
    unlink($dir . '/CHANGELOG.md');
    rmdir($dir);
    return [$code, implode("\n", $lines)];
  }

}
