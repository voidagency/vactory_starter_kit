<?php

namespace Drupal\Tests\vactory_dynamic_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\vactory_dynamic_field\Form\DynamicFieldScreenshot;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The form of the screenshots of the templates says it saved (Redmine #73160).
 *
 * /admin/config/system/dynamic-field-screenshots saved the screenshots without
 * the message "The configuration options have been saved.":
 * DynamicFieldScreenshot::submitForm() did not call the submit of
 * ConfigFormBase. The screenshots are saved as before.
 *
 * @group vactory_dynamic_field
 */
#[RunTestsInSeparateProcesses]
class ScreenshotSettingsSubmitTest extends KernelTestBase {

  use DeclaredDependenciesTrait;
  use UserCreationTrait;

  /**
   * A widget of vactory_dynamic_field_preview_test.
   */
  const WIDGET = 'vactory_dynamic_field_preview_test:filled';

  /**
   * The message of ConfigFormBase::submitForm().
   */
  const SAVED = 'The configuration options have been saved.';

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    $this->installWithDependencies([
      'file',
      'vactory_dynamic_field',
      'vactory_dynamic_field_preview_test',
    ]);
    $this->setUpCurrentUser([], ['administer site configuration']);
    // Messages of the installation of the modules.
    $this->container->get('messenger')->deleteAll();
  }

  /**
   * Submitted without a screenshot: the message, nothing saved.
   */
  public function testSubmitWithoutScreenshot(): void {
    $form_state = $this->submit([]);

    $this->assertFalse($form_state->hasAnyErrors());
    $this->assertSame([], $this->config('vactory_dynamic_field.screenshot_settings')->getRawData());
    $this->assertSavedMessage();
  }

  /**
   * Submitted with a screenshot: kept, made permanent, and the message.
   *
   * Characterization of the save: the same before and after #73160.
   */
  public function testSubmitWithScreenshot(): void {
    file_put_contents('public://screenshot.png', 'png');
    $file = File::create([
      'uri' => 'public://screenshot.png',
      'uid' => $this->container->get('current_user')->id(),
    ]);
    $file->setTemporary();
    $file->save();

    $form_state = $this->submit(['widget|' . self::WIDGET => ['fids' => (string) $file->id()]]);

    $this->assertFalse($form_state->hasAnyErrors(), implode(' ', array_map('strval', $form_state->getErrors())));
    $this->assertSame([
      'fid' => (int) $file->id(),
      'uri' => 'public://screenshot.png',
    ], $this->config('vactory_dynamic_field.screenshot_settings')->get(self::WIDGET));
    $this->assertTrue(File::load($file->id())->isPermanent());
    $this->assertSavedMessage();
  }

  /**
   * Submits the form of the screenshots, as its route does.
   */
  private function submit(array $values): FormState {
    $form_state = (new FormState())->setValues($values + ['op' => 'Save configuration']);
    $this->container->get('form_builder')->submitForm(DynamicFieldScreenshot::class, $form_state);
    return $form_state;
  }

  /**
   * The message of a saved configuration form is shown once.
   */
  private function assertSavedMessage(): void {
    $messages = array_map('strval', $this->container->get('messenger')->messagesByType('status'));
    $this->assertSame([self::SAVED], $messages);
  }

}
