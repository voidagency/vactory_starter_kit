<?php

namespace Drupal\Tests\vactory_core\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * No requirement of the profile accepts a development branch.
 *
 * A constraint such as "1.x-dev@dev || ^2.0" keeps a project on the branch it
 * has locked: a partial update (composer require … -W) does not move it, even
 * when that branch does not support the new Drupal core (Redmine #72346).
 *
 * Known cases are listed, each with its ticket, in
 * tests/fixtures/composer-dev-constraints.txt, and pinned to a commit
 * ("1.0.x-dev#<sha>"): a bare branch is cloned again on each composer update
 * and its code changes without a version (Redmine #72283).
 *
 * @group vactory_core
 */
class ComposerDevConstraintsTest extends UnitTestCase {

  /**
   * Only the known cases accept a development branch.
   */
  public function testNoDevConstraints(): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 5) . '/composer.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $found = [];
    foreach (['require', 'require-dev'] as $section) {
      foreach ($composer[$section] ?? [] as $package => $constraint) {
        if (preg_match('/(^|[\s|,])dev-|-dev\b|@dev\b/', $constraint)) {
          $found[] = $package;
        }
      }
    }
    sort($found);
    $known = $this->knownCases();
    $this->assertSame([], array_values(array_diff($found, $known)), 'Constraints that accept a development branch: require a release, or list the package with its ticket in tests/fixtures/composer-dev-constraints.txt.');
    $this->assertSame([], array_values(array_diff($known, $found)), 'Fixed cases still listed in tests/fixtures/composer-dev-constraints.txt: remove them.');
  }

  /**
   * Each known case is pinned to a commit of its branch.
   */
  public function testKnownDevConstraintsPinnedToCommit(): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__, 5) . '/composer.json'), TRUE, 512, JSON_THROW_ON_ERROR);
    $constraints = ($composer['require'] ?? []) + ($composer['require-dev'] ?? []);
    $unpinned = [];
    foreach ($this->knownCases() as $package) {
      if (isset($constraints[$package]) && !preg_match('/^[^\s|,@#]+-dev#[0-9a-f]{40}$/', $constraints[$package])) {
        $unpinned[$package] = $constraints[$package];
      }
    }
    $this->assertSame([], $unpinned, 'Development branches must be pinned to a commit: "<branch>-dev#<full sha>".');
  }

  /**
   * Returns the known cases (package names).
   *
   * @return string[]
   *   Package names, sorted.
   */
  private function knownCases(): array {
    $known = [];
    foreach (file(dirname(__DIR__, 2) . '/fixtures/composer-dev-constraints.txt', FILE_IGNORE_NEW_LINES) as $line) {
      $line = trim($line);
      if ($line !== '' && !str_starts_with($line, '#')) {
        $known[] = trim(explode('|', $line)[0]);
      }
    }
    sort($known);
    return $known;
  }

}
