<?php

namespace Drupal\vactory_dynamic_field_volatile\Plugin\vactory_dynamic_field\Platform;

use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\StreamWrapper\PrivateStream;
use Drupal\vactory_dynamic_field\VactoryDynamicFieldPluginBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A DF provider plugin.
 *
 * @PlatformProvider(
 *   id = "vactory_dynamic_field_volatile",
 *   title = @Translation("Vactory Dynamic Field Volatile")
 * )
 */
class VactoryDynamicFieldVolatile extends VactoryDynamicFieldPluginBase {

  /**
   * The folder of the volatile widgets, in the private files.
   */
  const DIRECTORY = 'volatile-df';

  /**
   * Extension path resolver service.
   *
   * @var \Drupal\Core\Extension\ExtensionPathResolver
   */
  protected $extensionPathResolver;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->extensionPathResolver = $container->get('extension.path.resolver');
    $instance->setWidgetsPath(static::widgetsDirectory($container->get('file_system')));
    return $instance;
  }

  /**
   * Returns the folder of the volatile widgets, created if needed.
   *
   * The widgets are written in private://volatile-df: the folder is read from
   * the private files path of the site (file_private_path), and created with
   * its parents. It was sites/default/private/volatile-df, created without
   * its parents and without check: a site without sites/default/private, or
   * whose private files are elsewhere, got warnings, and the lists of widgets
   * (the dummy page, the modal of the Dynamic Field) failed or did not see
   * the volatile widgets (Redmine #73138).
   *
   * @param \Drupal\Core\File\FileSystemInterface $file_system
   *   The file system.
   *
   * @return string
   *   The folder, relative to the root of Drupal when the private files path
   *   is, like sites/default/private. Without private files, the former
   *   folder, not created: the platform then has no widget.
   */
  public static function widgetsDirectory(FileSystemInterface $file_system): string {
    $private = rtrim((string) PrivateStream::basePath(), '/');
    if ($private === '') {
      return 'sites/default/private/' . static::DIRECTORY;
    }
    $uri = 'private://' . static::DIRECTORY;
    $file_system->prepareDirectory($uri, FileSystemInterface::CREATE_DIRECTORY);
    return $private . '/' . static::DIRECTORY;
  }

}
