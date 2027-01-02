<?php

namespace Drupal\vactory_migrate_ui\Form;

use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\file\Entity\File;

/**
 * Shared steps and CSV checks of the forms that import a migration CSV file.
 *
 * Step 1 uploads the file, step 2 confirms the import. The form defines
 * promptCallback(), the #ajax callback of the migration select.
 */
trait CsvImportFormTrait {

  /**
   * The step of the form: 1 to upload, 2 to confirm.
   *
   * @var int
   */
  protected $step = 1;

  /**
   * The import type, or strategy.
   *
   * @var string
   */
  protected $type;

  /**
   * The name of the migration config.
   *
   * @var string|null
   */
  protected $migrationId;

  /**
   * The uploaded CSV file IDs.
   *
   * @var array
   */
  protected $csv;

  /**
   * Builds step 1: the migration, then the file, the type and the button.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   * @param string|\Drupal\Core\StringTranslation\TranslatableMarkup $file_description
   *   The description of the file field.
   * @param array $type_element
   *   The element to choose the import type.
   *
   * @return array
   *   The form.
   */
  protected function buildUploadStep(array $form, FormStateInterface $form_state, $file_description, array $type_element) {
    $form['migration'] = [
      '#type'         => 'select',
      '#title'        => $this->t('Migration'),
      '#options'      => $this->getMigrationsList(),
      '#empty_option' => $this->t("-- Choose import --"),
      '#description'  => $this->t("Choose the import to perform."),
      '#required'     => TRUE,
      '#ajax'         => [
        'callback' => '::promptCallback',
        'wrapper'  => 'csv-container',
      ],
    ];

    $form['container'] = [
      '#type'       => 'container',
      '#attributes' => ['id' => 'csv-container'],
    ];

    if ($form_state->getValue('migration') !== NULL || isset($this->migrationId)) {
      $form['container']['csv'] = [
        '#type'              => 'managed_file',
        '#title'             => $this->t('CSV file'),
        '#name'              => 'csv',
        '#upload_location'   => 'private://migrate-tmp',
        '#upload_validators' => [
          'FileExtension' => ['extensions' => 'csv'],
        ],
        '#description'       => $file_description,
        '#required'          => TRUE,
      ];
      $form['container']['type'] = $type_element;
      $form['container']['submit'] = [
        '#type'        => 'submit',
        '#value'       => $this->t("Start process"),
        '#button_type' => 'primary',
      ];
    }

    return $form;
  }

  /**
   * Returns the help shown when the CSV MIME type is not allowed.
   *
   * @return \Drupal\Core\StringTranslation\TranslatableMarkup
   *   The message.
   */
  protected function csvUploadHelp() {
    $settings_url = Url::fromUri('base:/admin/structure/file-types/manage/document/edit', ['absolute' => TRUE])
      ->toString();
    return $this->t('If you\'re having trouble uploading the csv file. Add <strong><em>text/csv</em></strong> <a target="_blank" href=":settings_url"> to the allowed <em>MIME types</em></a>.', [':settings_url' => $settings_url]);
  }

  /**
   * Tells whether the CSV checks are skipped.
   *
   * They are, on the confirmation step and when the file is removed.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return bool
   *   TRUE to skip them.
   */
  protected function skipsUploadValidation(FormStateInterface $form_state) {
    return $this->step === 2 || $form_state->getTriggeringElement()['#name'] == 'csv_remove_button';
  }

  /**
   * Keeps the values of step 1 and moves to the confirmation step.
   *
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   */
  protected function storeUploadStep(FormStateInterface $form_state) {
    $form_state->setRebuild();
    $this->step = 2;
    $this->migrationId = $form_state->getValue('migration');
    $this->type = $form_state->getValue('type');
    $this->csv = $form_state->getValue('csv');
  }

  /**
   * Loads the uploaded CSV file.
   *
   * @return \Drupal\file\FileInterface|null
   *   The file.
   */
  protected function loadUploadedFile() {
    return File::load((int) reset($this->csv));
  }

  /**
   * Lists the migrations with a CSV source.
   *
   * @return array
   *   Labels keyed by migration config name.
   */
  private function getMigrationsList() {
    $config_factory = \Drupal::configFactory();
    $migrations = [];
    foreach ($config_factory->listAll('migrate_plus.migration.') as $name) {
      $config = $config_factory->get($name);
      if ($config->get('source.plugin') === 'csv') {
        $migrations[$name] = $config->get('label');
      }
    }
    return $migrations;
  }

  /**
   * Checks that each row of a CSV file has the expected number of columns.
   *
   * @param string $path
   *   The path of the file.
   * @param string $delimiter
   *   The CSV delimiter.
   * @param int $expected_columns
   *   The expected number of columns.
   *
   * @return array|false
   *   The status, and the first wrong line; FALSE if the file cannot be read.
   */
  public function isValidCsvContent($path, $delimiter, $expected_columns) {
    $index = 0;
    $handle = fopen($path, 'r');
    if ($handle === FALSE) {
      return FALSE;
    }

    while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== FALSE) {
      // Check if the row has the expected number of columns.
      if (count($row) != $expected_columns) {
        return ['status' => FALSE, 'line' => $index + 1];
      }
      $index++;
    }

    fclose($handle);
    return ['status' => TRUE];
  }

  /**
   * Reads the header of a CSV file.
   *
   * @param string $path
   *   The path of the file.
   * @param string $delimiter
   *   The CSV delimiter.
   *
   * @return array
   *   The header.
   */
  private function getCsvHeader($path, $delimiter) {
    $csv = fopen($path, 'r');
    if ($csv) {
      return fgetcsv($csv, NULL, $delimiter, '"', '\\');
    }
    return [];
  }

  /**
   * Gets the source of a migration.
   *
   * @param string $migration_id
   *   The name of the migration config.
   *
   * @return array
   *   The source settings.
   */
  private function getMigrationSource($migration_id) {
    return \Drupal::configFactory()->get($migration_id)->get('source');
  }

  /**
   * Gets the ID fields of a migration source.
   *
   * @param string $migration_id
   *   The name of the migration config.
   *
   * @return array
   *   The ID fields.
   */
  private function getMigrationId($migration_id) {
    return $this->getMigrationSource($migration_id)['ids'];
  }

  /**
   * Checks whether a column of a CSV file holds a duplicated value.
   *
   * @param string $file_path
   *   The path of the file.
   * @param string $delimiter
   *   The CSV delimiter.
   * @param string $column_name
   *   The column name.
   *
   * @return array|false
   *   The status, and the duplicated value; FALSE if the file cannot be read
   *   or the column is missing.
   */
  private function isColumnDuplicated($file_path, $delimiter, $column_name) {
    $handle = fopen($file_path, 'r');
    if ($handle === FALSE) {
      return FALSE;
    }
    $result = $this->findDuplicatedValue($handle, $delimiter, $column_name);
    fclose($handle);
    return $result;
  }

  /**
   * Looks for the first duplicated value of a column in an open CSV file.
   *
   * @param resource $handle
   *   The file, at its start.
   * @param string $delimiter
   *   The CSV delimiter.
   * @param string $column_name
   *   The column name.
   *
   * @return array|false
   *   The status, and the duplicated value; FALSE if the column is missing.
   */
  private function findDuplicatedValue($handle, $delimiter, $column_name) {
    $header = fgetcsv($handle, 0, $delimiter, '"', '\\');
    $column_index = array_search($column_name, $header);
    if ($column_index === FALSE) {
      return FALSE;
    }

    $values = [];
    while (($row = fgetcsv($handle, 0, $delimiter, '"', '\\')) !== FALSE) {
      if (!isset($row[$column_index])) {
        continue;
      }
      $value = $row[$column_index];
      if (in_array($value, $values)) {
        return ['status' => FALSE, 'value' => $value];
      }
      $values[] = $value;
    }
    return ['status' => TRUE];
  }

}
