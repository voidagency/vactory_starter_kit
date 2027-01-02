<?php

namespace Drupal\vactory_migrate_ui\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Migration import form.
 */
class Import extends ConfirmFormBase {

  use CsvImportFormTrait;

  /**
   * The rollback service.
   *
   * @var \Drupal\vactory_migrate\Services\Rollback
   */
  protected $rollbackService;

  /**
   * {@inheritDoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->rollbackService = $container->get('vactory_migrate.rollback');
    return $instance;
  }

  /**
   * Returns a unique string identifying the form.
   *
   * The returned ID should be a unique string that can be a valid PHP function
   * name, since it's used in hook implementation names such as
   * hook_form_FORM_ID_alter().
   *
   * @return string
   *   The unique string identifying the form.
   */
  public function getFormId() {
    return 'vactory_migrate_ui.import';
  }

  /**
   * Form constructor.
   *
   * @param array $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   *
   * @return array
   *   The form structure.
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    if ($this->step === 2) {
      return parent::buildForm($form, $form_state);
    }

    $description = $this->t('Load the csv file to import.<br>@message', ['@message' => $this->csvUploadHelp()]);
    $type_element = [
      '#type'        => 'radios',
      '#title'       => $this->t("Type d'import"),
      '#options'     => [
        'diff' => $this->t('Diff'),
        'full' => $this->t('Full'),
      ],
      '#description' => $this->t("<b>Diff</b> : Select this option if you want to import a differential file.<br><b>Full</b> : Choose this option if you want to completely replace the existing data.<br>"),
      '#required'    => TRUE,
    ];

    return $this->buildUploadStep($form, $form_state, $description, $type_element);
  }

  /**
   * Ajax callback: returns the CSV container.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return array
   *   The container element.
   */
  public function promptCallback(array $form, FormStateInterface $form_state) {
    return $form['container'];
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    if ($this->skipsUploadValidation($form_state)) {
      return;
    }
    $delimiter = \Drupal::config('vactory_migrate.settings')->get('delimiter');
    $migration_id = $form_state->getValue('migration');
    $csv = $form_state->getValue('csv');
    $this->migrationId = $migration_id;
    $this->csv = $csv;
    if (isset($csv)) {
      $this->validateCsv($form_state, $migration_id, $delimiter);
    }

    parent::validateForm($form, $form_state);
  }

  /**
   * Checks the header, the rows and the IDs of the uploaded CSV file.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string $migration_id
   *   The name of the migration config.
   * @param string $delimiter
   *   The CSV delimiter.
   */
  private function validateCsv(FormStateInterface $form_state, $migration_id, $delimiter) {
    $header = $this->getCsvHeader($this->getMigrationSource($migration_id)['path'], $delimiter);
    $file = $this->loadUploadedFile();
    $file_path = $file ? \Drupal::service('file_system')->realpath($file->getFileUri()) : NULL;

    $id = $this->getMigrationId($migration_id);
    if (count($id) != 1) {
      $form_state->setErrorByName('csv', $this->t('Migration should have only one id field'));
      return;
    }
    $id_column = reset($id);
    // fgetcsv() returns FALSE on an empty file.
    $uploaded_header = $this->getCsvHeader($file_path, $delimiter) ?: [];
    if (!in_array($id_column, $uploaded_header)) {
      $form_state->setErrorByName('csv', $this->t('The CSV file does not contain the ID column: @column', ['@column' => $id_column]));
      return;
    }

    if (!empty($header) && !empty(array_diff($header, $uploaded_header))) {
      $form_state->setErrorByName('csv', $this->t('The CSV file has an incorrect header.'));
    }

    $check_content = $this->isValidCsvContent($file_path, $delimiter, count($header));
    if (!$check_content['status']) {
      $form_state->setErrorByName('csv', $this->t('Invalid CSV content format at line @line', ['@line' => $check_content['line']]));
    }

    $check_duplicated_id = $this->isColumnDuplicated($file_path, $delimiter, $id_column);
    if (!$check_duplicated_id['status']) {
      $form_state->setErrorByName('csv', $this->t('CSV contains duplicated ID : @value', ['@value' => $check_duplicated_id['value']]));
    }
  }

  /**
   * Form submission handler.
   *
   * @param array $form
   *   An associative array containing the structure of the form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The current state of the form.
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $delimiter = \Drupal::config('vactory_migrate.settings')->get('delimiter');
    if ($this->step === 1) {
      $this->storeUploadStep($form_state);
      return;
    }
    $type = $this->type;
    $migration_id = $this->migrationId;

    // Get new file.
    $new_file = $this->loadUploadedFile();
    $new_file_path = \Drupal::service('file_system')
      ->realpath($new_file->getFileUri());
    $source = $this->getMigrationSource($migration_id);
    $original_file_path = $source['path'];
    if (str_starts_with($original_file_path, 'private://') || str_starts_with($original_file_path, 'temporary://') || str_starts_with($original_file_path, 'public://')) {
      $original_file_path = \Drupal::service('file_system')
        ->realpath($original_file_path);
    }

    // Prepare new file.
    if ($type == 'diff') {
      $this->appendCsv($new_file_path, $original_file_path, $delimiter);
    }
    if ($type == 'full') {
      $this->replaceCsv($new_file_path, $original_file_path);
    }

    // Lancer rollback.
    $pieces = explode('.', $migration_id);
    $id = end($pieces);

    $this->rollbackService->rollback($id);
    $url = Url::fromRoute('vactory_migrate_ui.import_confirmation')
      ->setRouteParameters(['migration' => $id]);

    $form_state->setRedirectUrl($url);
    // The rows are now in the migration source: drop the uploaded file.
    $new_file->delete();
  }

  /**
   * Appends the rows of a CSV file, without its header, to another one.
   *
   * @param string $source
   *   The path of the file to read.
   * @param string $destination
   *   The path of the file to append to.
   * @param string $delimiter
   *   The CSV delimiter.
   */
  private function appendCsv($source, $destination, $delimiter) {
    $sourceHandle = fopen($source, 'r');
    $destinationHandle = fopen($destination, 'a');
    // Skip the header row.
    fgetcsv($sourceHandle, NULL, $delimiter, '"', '\\');
    fseek($destinationHandle, 0, SEEK_END);
    fwrite($destinationHandle, PHP_EOL);
    while (($data = fgetcsv($sourceHandle, NULL, $delimiter, '"', '\\')) !== FALSE) {
      fputcsv($destinationHandle, $data, $delimiter, '"', '\\');
    }
    fclose($sourceHandle);
    fclose($destinationHandle);
  }

  /**
   * Replaces a CSV file by another one.
   *
   * @param string $source
   *   The path of the new file.
   * @param string $destination
   *   The path of the file to replace.
   */
  private function replaceCsv($source, $destination) {
    if (file_exists($source)) {
      unlink($destination);
      rename($source, $destination);
    }
  }

  /**
   * Returns the question to ask the user.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The form question. The page title will be set to this value.
   */
  public function getQuestion() {
    return $this->t('Do you want to rollback');
  }

  /**
   * Returns the route to go to if the user cancels the action.
   *
   * @return \Drupal\Core\Url
   *   A URL object.
   */
  public function getCancelUrl() {
    return new Url('vactory_migrate_ui.import');
  }

}
