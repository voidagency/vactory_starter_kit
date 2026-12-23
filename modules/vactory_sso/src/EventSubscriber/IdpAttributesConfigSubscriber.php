<?php

namespace Drupal\vactory_sso\EventSubscriber;

use Drupal\Core\Config\ConfigCrudEvent;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigFactoryInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Keeps only the attribute names of the identity provider in the config.
 *
 * The "Test configuration" of oauth_login_oauth2 saves everything the
 * identity provider returns for the administrator who tests (name, email,
 * identifiers…) in oauth_login_oauth2.settings, a config that is exported
 * and versioned. The attribute mapping only needs the names: the values are
 * emptied as soon as the config is saved (Redmine #73039).
 */
class IdpAttributesConfigSubscriber implements EventSubscriberInterface {

  /**
   * Config of oauth_login_oauth2.
   */
  public const CONFIG = 'oauth_login_oauth2.settings';

  /**
   * Keys where oauth_login_oauth2 stores the attributes of the provider.
   */
  public const KEYS = [
    'miniorange_oauth_client_attr_list_from_server',
    'miniorange_oauth_client_show_attr_list_from_server',
  ];

  public function __construct(
    protected ConfigFactoryInterface $configFactory,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [ConfigEvents::SAVE => 'onSave'];
  }

  /**
   * Empties the attribute values saved in the config of oauth_login_oauth2.
   */
  public function onSave(ConfigCrudEvent $event): void {
    if ($event->getConfig()->getName() === self::CONFIG) {
      self::stripValues($this->configFactory);
    }
  }

  /**
   * Empties the attribute values, keeps their names; saves only on change.
   *
   * @return bool
   *   TRUE if the config was changed.
   */
  public static function stripValues(ConfigFactoryInterface $config_factory): bool {
    $config = $config_factory->getEditable(self::CONFIG);
    $changed = FALSE;
    foreach (self::KEYS as $key) {
      $value = $config->get($key);
      $stripped = self::strip($value);
      if ($stripped !== $value) {
        $config->set($key, $stripped);
        $changed = TRUE;
      }
    }
    if ($changed) {
      $config->save();
    }
    return $changed;
  }

  /**
   * Attribute names without values, as the JSON text of 3.x.
   *
   * A mapping saved by oauth_login_oauth2 2.x is turned into that text too:
   * the schema of 3.x types the key as a string, and the config could not be
   * saved again with a mapping.
   */
  private static function strip(mixed $value): mixed {
    if (is_string($value) && $value !== '') {
      $value = json_decode($value, TRUE);
      return is_array($value) ? json_encode(self::emptyLeaves($value)) : '';
    }
    return is_array($value) ? json_encode(self::emptyLeaves($value)) : $value;
  }

  /**
   * Same keys, every leaf value replaced by an empty string.
   */
  private static function emptyLeaves(array $values): array {
    return array_map(static fn($value) => is_array($value) ? self::emptyLeaves($value) : '', $values);
  }

}
