<?php

namespace Drupal\Tests\vactory_timeout\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * Settings attached to the pages by vactory_timeout.
 *
 * @group vactory_timeout
 */
class TimeoutAttachmentsTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_timeout'];

  /**
   * A logged-in user gets the timeout settings on a page.
   */
  public function testSettingsAttachedForAuthenticatedUser(): void {
    $this->drupalLogin($this->createUser());

    $this->drupalGet('/user');
    $this->assertSession()->statusCodeEquals(200);
    $this->assertSession()->responseContains('"timeout_active"');
  }

}
