<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Config\Entity\ConfigEntityType;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Site\Settings;
use Drupal\Tests\UnitTestCase;

/**
 * What vactory_decoupled changes in the entity types.
 *
 * The reCAPTCHA constraint (Redmine #71808), and the entity types that the
 * API no longer exposes by default (Redmine #73265).
 *
 * @group vactory_decoupled
 */
class EntityTypeAlterTest extends UnitTestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    require_once dirname(__DIR__, 3) . '/vactory_decoupled.module';
  }

  /**
   * Returns an entity type that must receive the constraint once.
   */
  protected function entityTypeExpectingConstraint(): EntityTypeInterface {
    $entity_type = $this->createMock(EntityTypeInterface::class);
    $entity_type->expects($this->once())
      ->method('addConstraint')
      ->with('jsonapi_recaptcha');
    return $entity_type;
  }

  /**
   * A site without the Comment module keeps working.
   */
  public function testWithoutCommentEntityType(): void {
    $entity_types = ['node' => $this->entityTypeExpectingConstraint()];
    vactory_decoupled_entity_type_alter($entity_types);
    $this->assertArrayNotHasKey('comment', $entity_types);
  }

  /**
   * Nodes and comments both receive the constraint.
   */
  public function testWithCommentEntityType(): void {
    $entity_types = [
      'node' => $this->entityTypeExpectingConstraint(),
      'comment' => $this->entityTypeExpectingConstraint(),
    ];
    vactory_decoupled_entity_type_alter($entity_types);
  }

  /**
   * The entity types of the back office are internal, the others are not.
   */
  public function testBackOfficeEntityTypesAreInternal(): void {
    new Settings([]);
    $entity_types = $this->configEntityTypes();
    vactory_decoupled_entity_type_alter($entity_types);
    $this->assertTrue($entity_types['mailer_transport']->isInternal());
    $this->assertTrue($entity_types['webform']->isInternal());
    $this->assertTrue($entity_types['backup_migrate_destination']->isInternal());
    $this->assertTrue($entity_types['backup_migrate_settings']->isInternal());
    $this->assertTrue($entity_types['backup_migrate_schedule']->isInternal());
    $this->assertTrue($entity_types['backup_migrate_source']->isInternal());
    $this->assertFalse($entity_types['block']->isInternal());
  }

  /**
   * A site gives an entity type back in settings.php.
   */
  public function testSiteGivesEntityTypeBack(): void {
    new Settings(['vactory_decoupled_public_entity_types' => ['webform']]);
    $entity_types = $this->configEntityTypes();
    vactory_decoupled_entity_type_alter($entity_types);
    $this->assertTrue($entity_types['mailer_transport']->isInternal());
    $this->assertFalse($entity_types['webform']->isInternal());
  }

  /**
   * Returns real config entity types, and the node type the hook expects.
   */
  private function configEntityTypes(): array {
    $entity_types = ['node' => $this->entityTypeExpectingConstraint()];
    $ids = [
      'block',
      'mailer_transport',
      'webform',
      'backup_migrate_destination',
      'backup_migrate_schedule',
      'backup_migrate_settings',
      'backup_migrate_source',
    ];
    foreach ($ids as $id) {
      $entity_types[$id] = new ConfigEntityType(['id' => $id, 'provider' => 'test', 'config_prefix' => $id]);
    }
    return $entity_types;
  }

}
