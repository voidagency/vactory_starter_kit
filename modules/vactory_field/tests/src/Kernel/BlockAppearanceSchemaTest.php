<?php

namespace Drupal\Tests\vactory_field\Kernel;

use Drupal\block\Entity\Block;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The appearance settings of a block (width, spacing) follow their schema.
 *
 * Vactory_field adds them to the block form, saved as third party settings
 * of the block. Without schema, the config checker reports them as missing
 * schema, and a site that exports its blocks gets untyped values
 * (Redmine #72864).
 *
 * @group vactory_field
 */
#[RunTestsInSeparateProcesses]
class BlockAppearanceSchemaTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   *
   * Vactory_field is enabled without its dependencies and config: only its
   * schema and its block hooks are read.
   */
  protected static $modules = ['system', 'user', 'block', 'vactory_field'];

  /**
   * A block with both settings saves under the strict schema check.
   */
  public function testAppearanceSettingsHaveSchema(): void {
    // The schema of the modules of the profile is read when the profile is
    // the install profile, as on the sites.
    $this->setInstallProfile('vactory_starter_kit');
    $this->container->get('config.typed')->clearCachedDefinitions();
    $this->container->get('theme_installer')->install(['stark']);
    $block = Block::create([
      'id' => 'powered',
      'theme' => 'stark',
      'region' => 'content',
      'plugin' => 'system_powered_by_block',
    ]);
    $block->setThirdPartySetting('vactory_field', 'block_container', 'full_width');
    $block->setThirdPartySetting('vactory_field', 'container_spacing', 'big_space');
    $block->save();

    $saved = $this->config('block.block.powered')->get('third_party_settings.vactory_field');
    $this->assertSame(['block_container' => 'full_width', 'container_spacing' => 'big_space'], $saved);
    $this->assertTrue($this->container->get('config.typed')->hasConfigSchema('block.block.powered'));
  }

}
