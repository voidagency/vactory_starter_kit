<?php

namespace Drupal\Tests\vactory_core\Kernel;

use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\vactory_core\Functional\ConfigChangeRecorder;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Config changed by a test that fails is restored by the next one.
 *
 * VactoryExistingSiteBase records the values from before the test with
 * ConfigChangeRecorder and restores them in tearDown(), and again in setUp()
 * for a previous test whose setUp() or tearDown() failed before restoring
 * them (Redmine #73031). This test plays these steps on a real config and a
 * language override.
 *
 * @group vactory_core
 */
#[RunTestsInSeparateProcesses]
class ConfigChangeRecorderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'language'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system', 'language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->config('system.site')->set('name', 'Before')->set('slogan', 'Slogan before')->save();
    $this->container->get('language_manager')->getLanguageConfigOverride('fr', 'system.site')->set('name', 'Avant')->save();
  }

  /**
   * A change left by a failed test is restored by the next restore.
   */
  public function testChangeLeftByFailedTestIsRestored(): void {
    // Test 1 changes the config, twice for the name, then fails: no restore.
    $this->change('default', 'name', 'First change');
    $this->change('default', 'name', 'Second change');
    $this->change('default', 'slogan', 'Changed slogan');
    $this->change('fr', 'name', 'Changé');
    $this->assertTrue(ConfigChangeRecorder::hasPending());

    // Test 2 starts: setUp() restores what test 1 left.
    ConfigChangeRecorder::restore($this->container->get('config.factory'), $this->container->get('language_manager'));

    $this->assertFalse(ConfigChangeRecorder::hasPending());
    $this->assertSame('Before', $this->config('system.site')->get('name'));
    $this->assertSame('Slogan before', $this->config('system.site')->get('slogan'));
    $this->assertSame('Avant', $this->container->get('language_manager')->getLanguageConfigOverride('fr', 'system.site')->get('name'));
  }

  /**
   * Changes a key as VactoryExistingSiteBase::modifyConfigValue() does.
   */
  private function change(string $storage_key, string $key, string $value): void {
    $config = $storage_key === 'default'
      ? $this->container->get('config.factory')->getEditable('system.site')
      : $this->container->get('language_manager')->getLanguageConfigOverride($storage_key, 'system.site');
    ConfigChangeRecorder::record($storage_key, 'system.site', $key, $config->get($key));
    $config->set($key, $value)->save();
  }

}
