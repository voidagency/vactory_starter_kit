<?php

namespace Drupal\Tests\vactory_migrate_ui\ExistingSite;

use Drupal\Core\Form\FormState;
use Drupal\file\Entity\File;
use Drupal\vactory_migrate_ui\Form\Import;
use weitzman\DrupalTestTraits\ExistingSiteBase;

/**
 * The CSV import form of a migration: steps, validation, diff and full.
 *
 * @group vactory_migrate_ui
 */
class ImportFormTest extends ExistingSiteBase {

  /**
   * The name of the test migration config.
   *
   * @var string
   */
  protected $migrationConfig;

  /**
   * The ID of the test migration.
   *
   * @var string
   */
  protected $migrationId;

  /**
   * The URI of the CSV source of the test migration.
   *
   * @var string
   */
  protected $sourceUri;

  /**
   * The CSV delimiter set before the test.
   *
   * @var string|null
   */
  protected $previousDelimiter;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->migrationId = 'test_import_' . strtolower($this->randomMachineName(8));
    $this->migrationConfig = 'migrate_plus.migration.' . $this->migrationId;
    $this->sourceUri = 'public://' . $this->migrationId . '.csv';
    $this->writeCsv($this->sourceUri, "id,title\n1,One\n2,Two\n");

    $settings = \Drupal::configFactory()->getEditable('vactory_migrate.settings');
    $this->previousDelimiter = $settings->get('delimiter');
    $settings->set('delimiter', ',')->save();

    \Drupal::configFactory()->getEditable($this->migrationConfig)->setData([
      'id' => $this->migrationId,
      'label' => 'Import test',
      'source' => [
        'plugin' => 'csv',
        'path' => $this->sourceUri,
        'ids' => ['id'],
      ],
      'process' => [],
      'destination' => ['plugin' => 'entity:node', 'default_bundle' => 'page'],
    ])->save();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::configFactory()->getEditable($this->migrationConfig)->delete();
    \Drupal::configFactory()->getEditable('vactory_migrate.settings')
      ->set('delimiter', $this->previousDelimiter)->save();
    \Drupal::service('file_system')->delete($this->sourceUri);
    parent::tearDown();
  }

  /**
   * Writes a file.
   */
  protected function writeCsv(string $uri, string $content): void {
    file_put_contents(\Drupal::service('file_system')->realpath($uri) ?: $uri, $content);
  }

  /**
   * Creates an uploaded CSV file and returns its ID.
   */
  protected function upload(string $content): int {
    $uri = 'public://upload_' . strtolower($this->randomMachineName(8)) . '.csv';
    $this->writeCsv($uri, $content);
    $file = File::create(['uri' => $uri]);
    $file->save();
    $this->markEntityForCleanup($file);
    return (int) $file->id();
  }

  /**
   * Returns a new import form.
   */
  protected function form(): Import {
    return Import::create(\Drupal::getContainer());
  }

  /**
   * Runs the validation of step 1, returns the errors.
   */
  protected function validate(Import $form, int $fid): array {
    $form_state = (new FormState())
      ->setValues([
        'migration' => $this->migrationConfig,
        'csv' => [$fid],
        'type' => 'diff',
      ])
      ->setTriggeringElement(['#name' => 'op']);
    $build = [];
    $form->validateForm($build, $form_state);
    return array_map('strval', $form_state->getErrors());
  }

  /**
   * Step 1 lists CSV migrations; the upload fields come with a migration.
   */
  public function testBuildStepOne(): void {
    $form_state = new FormState();
    $build = $this->form()->buildForm([], $form_state);
    $this->assertSame('Import test', $build['migration']['#options'][$this->migrationConfig]);
    $this->assertSame('csv-container', $build['container']['#attributes']['id']);
    $this->assertArrayNotHasKey('csv', $build['container']);

    $form_state->setValue('migration', $this->migrationConfig);
    $build = $this->form()->buildForm([], $form_state);
    $this->assertSame('managed_file', $build['container']['csv']['#type']);
    $this->assertSame(['FileExtension' => ['extensions' => 'csv']], $build['container']['csv']['#upload_validators']);
    $this->assertSame(['diff', 'full'], array_keys($build['container']['type']['#options']));
    $this->assertSame('submit', $build['container']['submit']['#type']);
  }

  /**
   * A valid file passes; each kind of invalid file gets its error.
   */
  public function testValidation(): void {
    $this->assertSame([], $this->validate($this->form(), $this->upload("id,title\n3,Three\n")));
    $this->assertSame(
      ['csv' => 'The CSV file has an incorrect header.'],
      $this->validate($this->form(), $this->upload("id,name\n3,Three\n")),
    );
    $this->assertSame(
      ['csv' => 'Invalid CSV content format at line 3'],
      $this->validate($this->form(), $this->upload("id,title\n3,Three\n4\n")),
    );
    $this->assertSame(
      ['csv' => 'CSV contains duplicated ID : 3'],
      $this->validate($this->form(), $this->upload("id,title\n3,Three\n3,Again\n")),
    );
  }

  /**
   * The remove button of the upload skips the validation.
   */
  public function testRemoveButtonSkipsValidation(): void {
    $form_state = (new FormState())
      ->setValues([
        'migration' => $this->migrationConfig,
        'csv' => [$this->upload("bad\n")],
      ])
      ->setTriggeringElement(['#name' => 'csv_remove_button']);
    $build = [];
    $this->form()->validateForm($build, $form_state);
    $this->assertSame([], $form_state->getErrors());
  }

  /**
   * Runs both steps of the form with an uploaded file.
   */
  protected function submitBothSteps(string $type, string $content): FormState {
    $form = $this->form();
    $fid = $this->upload($content);
    $form_state = (new FormState())
      ->setValues([
        'migration' => $this->migrationConfig,
        'csv' => [$fid],
        'type' => $type,
      ]);
    $build = [];
    $form->submitForm($build, $form_state);
    $this->assertTrue($form_state->isRebuilding());

    // Step 2: the confirmation form.
    $build = $form->buildForm([], new FormState());
    $this->assertSame('Do you want to rollback', (string) $build['#title']);
    $this->assertArrayHasKey('actions', $build);

    $confirm_state = new FormState();
    $form->submitForm($build, $confirm_state);
    $url = $confirm_state->getRedirect();
    $this->assertSame('vactory_migrate_ui.import_confirmation', $url->getRouteName());
    $this->assertSame(['migration' => $this->migrationId], $url->getRouteParameters());
    $this->assertNull(File::load($fid), 'The uploaded file is deleted.');
    return $confirm_state;
  }

  /**
   * Diff: the rows of the uploaded file are appended to the source.
   */
  public function testDiffImport(): void {
    $this->submitBothSteps('diff', "id,title\n3,Three\n");
    $this->assertSame(
      "id,title\n1,One\n2,Two\n" . PHP_EOL . "3,Three\n",
      file_get_contents(\Drupal::service('file_system')->realpath($this->sourceUri)),
    );
  }

  /**
   * Full: the uploaded file replaces the source.
   */
  public function testFullImport(): void {
    $this->submitBothSteps('full', "id,title\n7,Seven\n");
    $this->assertSame(
      "id,title\n7,Seven\n",
      file_get_contents(\Drupal::service('file_system')->realpath($this->sourceUri)),
    );
  }

}
