<?php

namespace Drupal\Tests\vactory_decoupled\Unit;

use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Tests\UnitTestCase;

/**
 * The reCAPTCHA constraint added to entity types by vactory_decoupled.
 *
 * Redmine #71808.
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

}
