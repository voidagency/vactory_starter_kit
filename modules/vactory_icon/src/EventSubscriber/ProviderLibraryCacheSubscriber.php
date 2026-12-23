<?php

namespace Drupal\vactory_icon\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rebuilds the libraries when the icon provider changes.
 *
 * The provider adds its stylesheet to the icon picker library
 * (vactory_icon_library_info_alter()); the library definitions are cached,
 * so a new provider showed no icons until the caches were rebuilt
 * (Redmine #73058). Any save of the setting counts: settings form, drush,
 * config import.
 */
class ProviderLibraryCacheSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onConfigSave'];
  }

  /**
   * Invalidates the library definitions when the provider changes.
   */
  public function onConfigSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === 'vactory_icon.settings' && $event->isChanged('provider_plugin')) {
      $this->cacheTagsInvalidator->invalidateTags(['library_info']);
    }
  }

}
