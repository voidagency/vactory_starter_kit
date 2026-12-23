<?php

namespace Drupal\vactory_core;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\Discovery\RecursiveExtensionFilterCallback;
use Drupal\Core\Site\Settings;

/**
 * Finds the modules of the profile replaced by a copy (Redmine #71845).
 *
 * A project that copies a module of the profile into its own code base
 * (modules/custom, …) under the same machine name has the copy loaded by
 * Drupal: the module of the profile no longer receives its fixes nor its
 * update hooks, without any message. Read by the status report only, not on
 * each request. The list of the modules of the profile (a scan of its
 * directory, a few hundred milliseconds) is cached until the next cache
 * rebuild, which follows each deployment of new code.
 */
final class ProfileModuleCopies {

  /**
   * Guide linked from the status report.
   */
  public const GUIDE = 'https://github.com/voidagency/vactory_starter_kit/blob/3.x/docs/module-copies.md';

  /**
   * Cache ID of the list of the modules of the profile.
   */
  public const CID = 'vactory_core:profile_modules';

  /**
   * Creates the finder.
   *
   * @param string $root
   *   The Drupal root.
   * @param string $profilePath
   *   Path of the profile, relative to the Drupal root.
   * @param \Drupal\Core\Cache\CacheBackendInterface|null $cache
   *   Cache of the list of the modules of the profile, if any.
   */
  public function __construct(
    protected readonly string $root,
    protected readonly string $profilePath,
    protected readonly ?CacheBackendInterface $cache = NULL,
  ) {}

  /**
   * Creates the finder for the vactory_starter_kit profile of the site.
   *
   * @return static|null
   *   The finder, or NULL when the profile is not in the code base (or no
   *   extension list, as in unit tests).
   */
  public static function create(): ?static {
    if (!\Drupal::hasService('extension.list.profile')) {
      return NULL;
    }
    $profiles = \Drupal::service('extension.list.profile');
    if (!$profiles->exists('vactory_starter_kit')) {
      return NULL;
    }
    return new static(\Drupal::root(), $profiles->getPath('vactory_starter_kit'), \Drupal::cache());
  }

  /**
   * The installed modules loaded from elsewhere than the profile.
   *
   * @param string[] $loaded
   *   Path of each installed module, relative to the Drupal root, keyed by
   *   module name.
   *
   * @return array<string, array{loaded: string, profile: string}>
   *   Path loaded and path of the module in the profile, keyed by module name.
   */
  public function find(array $loaded): array {
    $copies = [];
    $profile = $this->profileModules();
    foreach (array_intersect_key($loaded, $profile) as $name => $path) {
      if ($path !== $profile[$name]) {
        $copies[$name] = ['loaded' => $path, 'profile' => $profile[$name]];
      }
    }
    ksort($copies);
    return $copies;
  }

  /**
   * The modules of the profile, as Drupal discovers them on a site.
   *
   * Same filter as the extension discovery of core, tests excluded.
   *
   * @return string[]
   *   Path of each module, relative to the Drupal root, keyed by module name.
   */
  public function profileModules(): array {
    $cached = $this->cache?->get(static::CID);
    if ($cached && $cached->data['path'] === $this->profilePath) {
      return $cached->data['modules'];
    }
    $modules = $this->scanProfile();
    $this->cache?->set(static::CID, ['path' => $this->profilePath, 'modules' => $modules]);
    return $modules;
  }

  /**
   * Scans the profile directory for the .info.yml files of its modules.
   *
   * @return string[]
   *   Path of each module, relative to the Drupal root, keyed by module name.
   */
  protected function scanProfile(): array {
    $directory = $this->root . '/' . $this->profilePath;
    if (!is_dir($directory . '/modules')) {
      return [];
    }
    $filter = new RecursiveExtensionFilterCallback(Settings::get('file_scan_ignore_directories', []), FALSE);
    $files = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
      new \RecursiveDirectoryIterator($directory, \FilesystemIterator::KEY_AS_PATHNAME | \FilesystemIterator::CURRENT_AS_SELF | \FilesystemIterator::SKIP_DOTS),
      [$filter, 'accept'],
    ));
    $modules = [];
    foreach ($files as $file) {
      // The directory iterator itself (CURRENT_AS_SELF), as in core.
      $subpath = $file->getSubPath();
      if (!str_starts_with($subpath, 'modules')) {
        continue;
      }
      // A name declared twice in the profile keeps the first path found.
      $modules[$file->getBasename('.info.yml')] ??= $this->profilePath . '/' . $subpath;
    }
    return $modules;
  }

}
