<?php

namespace Drupal\Tests\vactory_content_package\Unit;

use Drupal\Core\Archiver\ArchiverManager;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_content_package\Services\ContentPackageArchiverManager;

/**
 * The archiver manager is built without a dynamic property.
 *
 * Until 3.4.1 (Redmine #73166), the constructor set an undeclared
 * $entityFieldManager property: deprecated since PHP 8.2, an error in PHP 9.
 *
 * @group vactory_content_package
 */
class ArchiverManagerPropertiesTest extends UnitTestCase {

  /**
   * Building the service raises no deprecation and keeps its dependency.
   */
  public function testConstructorDeclaresItsProperties(): void {
    $deprecations = [];
    set_error_handler(function (int $level, string $message) use (&$deprecations): bool {
      $deprecations[] = $message;
      return TRUE;
    }, E_DEPRECATED | E_USER_DEPRECATED);
    try {
      $entity_field_manager = $this->createMock(EntityFieldManagerInterface::class);
      $manager = new ContentPackageArchiverManager(
        $this->createMock(FileSystemInterface::class),
        $this->createMock(ArchiverManager::class),
        $this->createMock(MessengerInterface::class),
        $this->createMock(EntityTypeManagerInterface::class),
        $entity_field_manager,
      );
    }
    finally {
      restore_error_handler();
    }

    $this->assertSame([], $deprecations);
    $property = new \ReflectionProperty($manager, 'entityFieldManager');
    $this->assertSame($entity_field_manager, $property->getValue($manager));
  }

}
