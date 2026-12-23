<?php

namespace Drupal\Tests\vactory_icon\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\vactory_icon\Form\VactoryIconSettingsForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The icon picker gets the stylesheet of a new provider at once.
 *
 * The provider adds its stylesheet to the icon picker library; the library
 * definitions are cached, so the provider chosen in the settings form showed
 * no icons until the caches were rebuilt (Redmine #73058).
 *
 * @group vactory_icon
 */
#[RunTestsInSeparateProcesses]
class ProviderLibraryCacheTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'vactory_icon'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['system']);
    $directory = 'public://vactory_icon';
    $this->container->get('file_system')->prepareDirectory($directory, 1);
    file_put_contents('public://vactory_icon/style.css', '.icon-home:before { content: "\e000"; }');
  }

  /**
   * Choosing a provider in the settings form adds its stylesheet.
   */
  public function testProviderChoiceRebuildsLibrary(): void {
    $this->assertSame([], $this->pickerStylesheets());

    $form_state = (new FormState())->setValues([
      'provider_plugin' => 'xml_icon_provider',
      'xml_source_url' => '/icons.svg',
    ]);
    $this->container->get('form_builder')->submitForm(VactoryIconSettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame('xml_icon_provider', $this->config('vactory_icon.settings')->get('provider_plugin'));

    // Next request: the definitions come from the cache, if still valid.
    $this->container->get('library.discovery')->reset();
    $this->assertCount(1, $this->pickerStylesheets());
  }

  /**
   * Stylesheets of the icon picker library from public://vactory_icon.
   *
   * The definitions are saved to the cache, as at the end of a request.
   */
  private function pickerStylesheets(): array {
    $library = $this->container->get('library.discovery')->getLibraryByName('vactory_icon', 'vactory_icon.fonticonpicker');
    $this->container->get('library.discovery')->destruct();
    return array_values(array_filter(array_column($library['css'], 'data'), fn ($path) => str_contains($path, 'vactory_icon/style.css')));
  }

}
