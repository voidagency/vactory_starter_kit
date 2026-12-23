<?php

namespace Drupal\Tests\vactory_locator\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\vactory_locator\Entity\LocatorEntity;

/**
 * Revision pages of the Locator Entity: history, view, revert, delete.
 *
 * @group vactory_locator
 */
class LocatorRevisionPagesTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_locator'];

  /**
   * Every revision page answers, and a revision can be deleted.
   */
  public function testRevisionPages(): void {
    $locator = LocatorEntity::create([
      'type' => 'vactory_locator',
      'name' => 'Agence test révision',
    ]);
    $locator->save();
    $first = (int) $locator->getRevisionId();
    $locator->setName('Agence test révision 2');
    $locator->setNewRevision(TRUE);
    $locator->save();

    $admin = $this->createUser([], NULL, TRUE);
    $this->drupalLogin($admin);
    $base = '/admin/structure/locator_entity/' . $locator->id() . '/revisions';

    $this->drupalGet($base);
    $this->assertSession()->statusCodeEquals(200);
    $this->drupalGet("$base/$first/view");
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('Agence test révision');
    $this->drupalGet("$base/$first/revert");
    $this->assertSession()->statusCodeEquals(200);

    $this->drupalGet("$base/$first/delete");
    $this->assertSession()->statusCodeEquals(200);
    $this->submitForm([], 'Delete');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->pageTextContains('has been deleted');
    // The deleted revision is no longer listed in the history.
    $this->drupalGet($base);
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->linkByHrefNotExists("$base/$first/view");

    // Removed before the module is uninstalled by the base class.
    $locator->delete();
  }

}
