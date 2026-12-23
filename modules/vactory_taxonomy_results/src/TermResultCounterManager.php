<?php

namespace Drupal\vactory_taxonomy_results;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\vactory_taxonomy_results\Attribute\TermResultCounter;

/**
 * Term result counter plugin manager.
 */
class TermResultCounterManager extends DefaultPluginManager {

  /**
   * {@inheritDoc}
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    // Plugins are declared by attribute; the annotation, deprecated by the
    // core, is still read: the plugins of the profile and of the projects use
    // it (Redmine #73149).
    parent::__construct(
      'Plugin/TermResultCounter',
      $namespaces,
      $module_handler,
      'Drupal\vactory_taxonomy_results\TermResultCounterInterface',
      TermResultCounter::class,
      'Drupal\vactory_taxonomy_results\Annotation\TermResultCounter'
    );
    $this->alterInfo('term_result_counter_info');
    $this->setCacheBackend($cache_backend, 'term_result_counter_info_plugins');
  }

}
