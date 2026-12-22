<?php

namespace Drupal\vactory_google_map_field\EventSubscriber;

use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\vactory_google_map_field\GoogleMapsApiKey;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Rebuilds the libraries when a Google Maps key of the site changes.
 *
 * The key is part of the URL of the google-map-apis library, and library
 * definitions are cached.
 */
class ApiKeyConfigSubscriber implements EventSubscriberInterface {

  public function __construct(
    protected CacheTagsInvalidatorInterface $cacheTagsInvalidator,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::SAVE => 'onChange',
      ConfigEvents::DELETE => 'onChange',
    ];
  }

  /**
   * Invalidates the library definitions when the key config changes.
   */
  public function onChange(ConfigCrudEvent $event): void {
    if (in_array($event->getConfig()->getName(), [GoogleMapsApiKey::CONFIG, GoogleMapsApiKey::LOCATOR_CONFIG], TRUE)) {
      $this->cacheTagsInvalidator->invalidateTags(['library_info']);
    }
  }

}
