<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\path_alias\AliasRepositoryInterface;

/**
 * Alias repository that looks up like a MySQL or MariaDB database.
 *
 * Their default collations hold a letter with and without accent as equal;
 * SQLite, used by the Kernel tests, does not. Lookups go to the real
 * repository, with the accents of the looked up path removed first.
 */
class LooseCollationAliasRepository implements AliasRepositoryInterface {

  public function __construct(protected AliasRepositoryInterface $inner) {
  }

  /**
   * {@inheritdoc}
   */
  public function preloadPathAlias($preloaded, $langcode) {
    return $this->inner->preloadPathAlias($preloaded, $langcode);
  }

  /**
   * {@inheritdoc}
   */
  public function lookupBySystemPath($path, $langcode) {
    return $this->inner->lookupBySystemPath($this->unaccent($path), $langcode);
  }

  /**
   * {@inheritdoc}
   */
  public function lookupByAlias($alias, $langcode) {
    return $this->inner->lookupByAlias($this->unaccent($alias), $langcode);
  }

  /**
   * {@inheritdoc}
   */
  public function pathHasMatchingAlias($initial_substring) {
    return $this->inner->pathHasMatchingAlias($this->unaccent($initial_substring));
  }

  /**
   * Replaces the accented letters used by the tests.
   */
  private function unaccent(string $path): string {
    return strtr($path, ['é' => 'e', 'É' => 'E', 'ſ' => 's']);
  }

}
