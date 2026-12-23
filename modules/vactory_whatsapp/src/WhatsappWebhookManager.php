<?php

namespace Drupal\vactory_whatsapp;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\vactory_whatsapp\Attribute\WhatsappWebhookCallback;

/**
 * Whatsapp Webhook Manager.
 */
class WhatsappWebhookManager extends DefaultPluginManager {

  /**
   * {@inheritDoc}
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    // Plugins are declared by attribute; the annotation, deprecated by the
    // core, is still read: the plugins of the profile and of the projects use
    // it (Redmine #73149).
    parent::__construct(
      'Plugin/WhatsappWebhookCallback',
      $namespaces,
      $module_handler,
      'Drupal\vactory_whatsapp\WhatsappWebhookCallbackInterface',
      WhatsappWebhookCallback::class,
      'Drupal\vactory_whatsapp\Annotation\WhatsappWebhookCallback'
    );
    $this->setCacheBackend($cache_backend, 'whatsapp_webhook_info_plugins');
  }

  /**
   * Get whatsapp webhook callback plugin definitions by field.
   */
  public function getDefinitionsByField($field) {
    $definitions = $this->getDefinitions();
    $definitions = array_filter($definitions, function ($definition) use ($field) {
      return in_array($field, $definition['fields']);
    });
    return $definitions;
  }

}
