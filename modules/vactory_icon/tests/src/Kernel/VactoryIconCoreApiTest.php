<?php

namespace Drupal\Tests\vactory_icon\Kernel;

use Drupal\Core\Hook\Attribute\LegacyRequirementsHook;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Vactory_icon uses the current core API (Redmine #73034).
 *
 * The status report warning is given by hook_runtime_requirements(), the
 * legacy hook_requirements() being marked for Drupal before 11.3. Icon
 * providers are declared by attribute; those declared by annotation, as a
 * project may still do, are still found.
 *
 * @group vactory_icon
 */
#[RunTestsInSeparateProcesses]
class VactoryIconCoreApiTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'vactory_icon', 'vactory_icon_test'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The status report of the user module counts the accounts.
    $this->installEntitySchema('user');
    $this->installConfig(['system']);
  }

  /**
   * Without provider, the status report warns; with one, it does not.
   */
  public function testStatusReport(): void {
    // Drupal 11.3 and later run the OOP hook, not the marked legacy one.
    if (version_compare(\Drupal::VERSION, '11.3', '>=')) {
      $this->assertTrue($this->container->get('module_handler')->hasImplementations('runtime_requirements', 'vactory_icon'));
      $this->container->get('module_handler')->loadInclude('vactory_icon', 'install');
      $legacy = new \ReflectionFunction('vactory_icon_requirements');
      $this->assertNotEmpty($legacy->getAttributes(LegacyRequirementsHook::class));
    }

    $requirements = $this->container->get('system.manager')->listRequirements();
    $this->assertArrayHasKey('vactory_icon', $requirements);
    $this->assertEquals('Icons', (string) $requirements['vactory_icon']['title']);

    $this->config('vactory_icon.settings')->set('provider_plugin', 'xml_icon_provider')->save();
    $requirements = $this->container->get('system.manager')->listRequirements();
    $this->assertArrayNotHasKey('vactory_icon', $requirements);
  }

  /**
   * Providers declared by attribute and by annotation are found.
   */
  public function testProviderDiscovery(): void {
    $manager = $this->container->get('plugin.manager.vactory_icon');
    $descriptions = array_map(fn ($definition) => (string) $definition['description'], $manager->getDefinitions());
    ksort($descriptions);
    $this->assertSame([
      'annotation_test_icon_provider' => 'Annotation test',
      'attribute_test_icon_provider' => 'Attribute test',
      'icomoon_icon_provider' => 'Icomoon',
      'xml_icon_provider' => 'XML source',
    ], $descriptions);
    $this->assertSame('Icomoon', (string) $manager->createInstance('icomoon_icon_provider')->description());
  }

}
