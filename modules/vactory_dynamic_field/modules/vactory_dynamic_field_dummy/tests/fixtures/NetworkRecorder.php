<?php

namespace Drupal\Tests\vactory_dynamic_field_dummy\Fixtures;

/**
 * Stream wrapper for network protocols that records and refuses every request.
 *
 * Stands for a host without network access: a read of a remote URL (as with
 * file_get_contents()) fails, and the test sees which URL was asked for.
 */
final class NetworkRecorder {

  /**
   * Network protocols of PHP replaced.
   */
  private const PROTOCOLS = ['http', 'https', 'ftp', 'ftps'];

  /**
   * URLs asked for since the wrappers were replaced.
   *
   * @var string[]
   */
  public static array $requests = [];

  /**
   * Stream context, set by PHP.
   *
   * @var resource|null
   */
  public $context;

  /**
   * Replaces the network wrappers of PHP.
   */
  public static function register(): void {
    self::$requests = [];
    foreach (self::PROTOCOLS as $protocol) {
      stream_wrapper_unregister($protocol);
      stream_wrapper_register($protocol, self::class, STREAM_IS_URL);
    }
  }

  /**
   * Gives back the network wrappers of PHP.
   */
  public static function unregister(): void {
    foreach (self::PROTOCOLS as $protocol) {
      stream_wrapper_restore($protocol);
    }
  }

  // Method names of a PHP stream wrapper.
  // phpcs:disable Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps

  /**
   * Records the URL and refuses to open it.
   */
  public function stream_open(string $path, string $mode, int $options, ?string &$opened_path): bool {
    self::$requests[] = $path;
    return FALSE;
  }

  /**
   * Records the URL and says it does not exist.
   */
  public function url_stat(string $path, int $flags): array|false {
    self::$requests[] = $path;
    return FALSE;
  }

  // phpcs:enable

}
