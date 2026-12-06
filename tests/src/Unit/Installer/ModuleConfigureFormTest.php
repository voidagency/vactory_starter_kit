<?php

namespace Drupal\Tests\vactory_starter_kit\Unit\Installer;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\UnitTestCase;
use Drupal\vactory_starter_kit\Installer\Form\ModuleConfigureForm;
use Drupal\vactory_starter_kit\OptionalModulesManager;

/**
 * The optional modules step of the installer builds its form.
 *
 * Drupal 11 requires the typed config manager in the constructor of
 * ConfigFormBase: without it the installer stopped with an ArgumentCountError
 * at this step (Redmine #72201).
 *
 * @coversDefaultClass \Drupal\vactory_starter_kit\Installer\Form\ModuleConfigureForm
 * @group vactory_starter_kit
 */
class ModuleConfigureFormTest extends UnitTestCase {

  /**
   * The form is created from the container, as the installer does.
   *
   * @covers ::create
   */
  public function testCreateFromContainer(): void {
    $container = new ContainerBuilder();
    $container->set('config.factory', $this->createMock(ConfigFactoryInterface::class));
    $container->set('config.typed', $this->createMock(TypedConfigManagerInterface::class));
    $container->set('plugin.manager.vactory_decoupled.optional_modules', $this->createMock(OptionalModulesManager::class));

    $form = ModuleConfigureForm::create($container);

    $this->assertSame('vactory_decoupled_module_configure_form', $form->getFormId());
  }

}
