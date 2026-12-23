<?php

namespace Drupal\Tests\vactory_core\ExistingSite;

use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;

/**
 * VactoryExistingSiteBase::modifyConfigValue() restores the original value.
 *
 * A test that changed the same key twice got the value of its first change
 * back at tearDown, not the value from before the test: invalid OAuth keys
 * were left on the test site (Redmine #72187).
 *
 * @group vactory_core
 */
class ModifyConfigValueTest extends VactoryExistingSiteBase {

  /**
   * Two changes of the same key, then the restore of tearDown.
   */
  public function testTwoChangesRestoreTheOriginalValue(): void {
    $config = \Drupal::configFactory()->getEditable('system.site');
    $original = $config->get('slogan');

    $this->modifyConfigValue('system.site', 'slogan', 'First change 72187');
    $this->modifyConfigValue('system.site', 'slogan', 'Second change 72187');
    $this->assertSame('Second change 72187', \Drupal::config('system.site')->get('slogan'));

    // The restore that tearDown runs.
    $restore = new \ReflectionMethod(parent::class, 'restoreConfigs');
    $restore->invoke($this);
    \Drupal::configFactory()->reset('system.site');
    $this->assertSame($original, \Drupal::config('system.site')->get('slogan'));
  }

}
