<?php

namespace Drupal\vactory_decoupled_revalidator;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\vactory_decoupled_revalidator\Attribute\Revalidator;

/**
 * Revalidator plugin manager.
 */
class RevalidatorPluginManager extends DefaultPluginManager implements RevalidatorManagerInterface {

  /**
   * Constructs RevalidatorPluginManager object.
   *
   * @param \Traversable $namespaces
   *   An object that implements \Traversable which contains the root paths
   *   keyed by the corresponding namespace to look for plugin implementations.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   Cache backend instance to use.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler to invoke the alter hook with.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    // Plugins are declared by attribute; the annotation, deprecated by the
    // core, is still read: the plugins of the profile and of the projects use
    // it (Redmine #73149).
    parent::__construct(
      'Plugin/Revalidator',
      $namespaces,
      $module_handler,
      'Drupal\vactory_decoupled_revalidator\RevalidatorInterface',
      Revalidator::class,
      'Drupal\vactory_decoupled_revalidator\Annotation\Revalidator'
    );
    $this->alterInfo('revalidator_info');
    $this->setCacheBackend($cache_backend, 'revalidator_plugins');
  }

}
