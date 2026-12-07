<?php

namespace Drupal\vactory_extended_seo\Form;

use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\Core\Messenger\MessengerInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Drupal\file\Entity\File;
use Drupal\path_alias\Entity\PathAlias;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Provide settings form for static hreflang.
 */
class ImportFile extends ConfigFormBase {

  /**
   * Purge mode: delete every imported SEO entity.
   */
  public const DELETE_ALL = -1;

  /**
   * Purge mode: delete the entities of the last imported file.
   */
  public const DELETE_LAST = 1;

  /**
   * IDs of the SEO entities imported by the current batch.
   *
   * Public property already shipped: its name is kept.
   *
   * @var array
   */
  // phpcs:ignore Drupal.NamingConventions.ValidVariableName.LowerCamelName
  public $imported_ids;

  /**
   * The languages of the site.
   *
   * @var \Drupal\Core\Language\LanguageInterface[]
   */
  protected $activeLanguages;

  /**
   * The entity type manager.
   *
   * @var mixed
   */
  protected mixed $manager;

  /**
   * The current user.
   *
   * @var \Drupal\Core\Session\AccountProxyInterface
   */
  protected AccountProxyInterface $account;

  /**
   * Gets the configuration names that will be editable.
   *
   * @return array
   *   An array of configuration object names that are editable if called in
   *   conjunction with the trait's config() method.
   */
  protected function getEditableConfigNames() {
    return ['vactory_extended_seo_import.settings'];
  }

  /**
   * Constructs the import form.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $config_factory
   *   The factory for configuration objects.
   * @param \Drupal\Core\Config\TypedConfigManagerInterface $typed_config_manager
   *   The typed config manager.
   * @param \Drupal\Core\Language\LanguageManagerInterface $language_manager
   *   The language manager.
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Session\AccountProxyInterface $current_user
   *   The current user, owner of the imported SEO entities.
   */
  public function __construct(ConfigFactoryInterface $config_factory, TypedConfigManagerInterface $typed_config_manager, LanguageManagerInterface $language_manager, EntityTypeManagerInterface $entity_type_manager, AccountProxyInterface $current_user) {
    parent::__construct($config_factory, $typed_config_manager);
    $this->imported_ids = [];
    $this->activeLanguages = $language_manager->getLanguages();
    $this->manager = $entity_type_manager;
    $this->account = $current_user;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get('language_manager'),
      $container->get('entity_type.manager'),
      $container->get('current_user'),
    );
  }

  /**
   * Returns a unique string identifying the form.
   *
   * The returned ID should be a unique string that can be a valid PHP function
   * name since it's used in hook implementation names such as
   * hook_form_FORM_ID_alter().
   *
   * @return string
   *   The unique string identifying the form.
   */
  public function getFormId() {
    return 'vactory_extended_seo_import_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['file_instructions'] = [
      '#markup' => $this->t("<b>The mapping between the entity and the target node is based on a priority
                    computation :<br/> First we check if you provided the node id to be used if not then we perform
                    a lookup based on the title if neither of the two columns are mentioned we try to perform a lookup
                    based on the url column which must have a valid slug without the language prefix !</b> <br/>"),
    ];
    $form['file_data'] = [
      '#type' => 'managed_file',
      '#name' => 'avis_data',
      '#title' => $this->t('Hreflang mapping data (CSV)'),
      '#size' => 30,
      '#description' => '<b><a href="/modules/custom/vactory_extended_seo/artifacts/model.csv" >' .
      $this->t("CSV file example") . '</b></a><br/>' .
      '<a href="/admin/structure/file-types/manage/document/edit" target="_blank">' .
      $this->t("Check if csv extension is enabled") . '</a>',
      '#upload_validators' => [
        'file_validate_extensions' => ['csv'],
        'file_validate_size' => [1 * 1024 * 1024],
      ],
      '#upload_location' => 'private://vactory_extended_seo/',
      '#default_value' => $this->config('vactory_extended_seo_import.settings')->get('file_data') ?: '',
    ];

    $form['import_type'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Use Batch import (especially for large dataset)'),
      '#size' => 10,
      '#maxlength' => 255,
      '#default_value' => 0,
    ];

    $form['batch_size'] = [
      '#type' => 'textfield',
      '#attributes' => [
        ' type' => 'number',
      ],
      '#title' => $this->t('Batch size'),
      '#default_value' => 500,
      '#states' => [
        'visible' => [
          ':input[name="import_type"]' => ["checked" => TRUE],
        ],
      ],
    ];

    $form['purge_last'] = [
      '#type' => 'submit',
      '#value' => $this->t('Purge ONLY last imported data'),
      '#submit' => ['::purgeAction'],
    ];

    $form['purge_all_label'] = [
      '#markup' => $this->t("<br/>The following button is to be used carefully
                    because it will delete all previously imported Entities!<br/>"),
    ];
    $form['purge_all'] = [
      '#type' => 'submit',
      '#value' => $this->t('Purge ALL DATA'),
      '#submit' => ['::purgeAction'],
    ];

    return parent::buildForm($form, $form_state);
  }

  /**
   * Imports one row of the CSV file.
   *
   * @param array $data
   *   The row: node ID, URL, title and language.
   * @param array $header
   *   The header of the CSV file.
   *
   * @return void
   *   Nothing.
   */
  public function rowHandler($data, $header) {
    $node = $data[0];
    [$nid, $seo_entity] = $this->findSeoEntity($data);
    $alternates = $this->alternates($data, $header);
    if (empty($seo_entity)) {
      $seo_entity = $this->manager->getStorage('vactory_extended_seo')->create([
        'name' => "node.$node",
        'node_id' => $nid,
        'user_id' => $this->account->id(),
      ] + $alternates);
    }
    else {
      foreach ($alternates as $field => $value) {
        $seo_entity->set($field, $value);
      }
    }
    $seo_entity->save();
    $this->imported_ids[] = $seo_entity?->id();
  }

  /**
   * Finds the node and its SEO entity of a CSV row.
   *
   * By node ID, else by title and language, else by URL alias and language.
   *
   * @param array $data
   *   The row: node ID, URL, title and language.
   *
   * @return array
   *   The node ID (or NULL) and the SEO entity (or a falsy value).
   */
  protected function findSeoEntity(array $data): array {
    [$node, $url, $title, $lang] = $data;
    $nid = NULL;
    $seo_entity = NULL;
    if (!empty($node)) {
      $nid = $node;
      $seo_entity = $this->manager->getStorage('vactory_extended_seo')->loadByProperties([
        'node_id' => $node,
      ]);
      $seo_entity = reset($seo_entity);
    }
    elseif (!empty($title) && !empty($lang)) {
      $nid = $this->manager->getStorage('node')
        ->loadByProperties([
          'title' => trim($title),
          'langcode' => $lang,
        ]);
      $nid = reset($nid);
      if (!empty($nid)) {
        $seo_entity = $this->manager->loadByProperties(['node_id' => $nid]);
        $seo_entity = reset($seo_entity);
      }
    }
    elseif (!empty($url) && !empty($lang)) {
      $path_alias_manager = $this->manager->getStorage('path_alias');
      $alias_objects = $path_alias_manager->loadByProperties([
        'alias'     => $url,
        'langcode' => $lang,
      ]);
      $alias = reset($alias_objects);
      $alias = $alias instanceof PathAlias ? $alias->getPath() : '';
      $nid = explode("/", $alias);
      $nid = end($nid);
      $seo_entity = $nid ? $this->manager->getStorage('vactory_extended_seo')
        ->loadByProperties(['node_id' => $nid]) : NULL;
      $seo_entity = reset($seo_entity);
    }
    return [$nid, $seo_entity];
  }

  /**
   * Returns the alternate URLs of a CSV row, keyed by SEO entity field.
   *
   * @param array $data
   *   The row.
   * @param array $header
   *   The header of the CSV file: column index keyed by column name.
   *
   * @return array
   *   The values of the alternate_* fields, for the languages of the site that
   *   have a hreflang_* column.
   */
  protected function alternates(array $data, array $header): array {
    $alternates = [];
    foreach (array_keys($this->activeLanguages) as $lang) {
      if (array_key_exists("hreflang_$lang", $header)) {
        $alternates['alternate_' . str_replace('-', '_', $lang)] = $data[$header["hreflang_$lang"]];
      }
    }
    return $alternates;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $import_type = $form_state->getValue('import_type');
    if ($import_type) {
      $this->batch_form_submit($form, $form_state);
      return;
    }
    // Get the uploaded file ID.
    $fid = $form_state->getValue('file_data')[0];
    $file = File::load($fid);
    if ($file) {
      $file_path = $file->getFileUri();
      $file_handle = fopen($file_path, 'rb');
      if ($file_handle !== FALSE) {
        // Skip the header row.
        $header = fgetcsv($file_handle, 0, ';');
        // Flip the array to use the header as keys.
        $header = array_flip($header);

        // Loop through each row in the CSV.
        while (($data = fgetcsv($file_handle, 0, ';')) !== FALSE) {
          $this->rowHandler($data, $header);
        }
        fclose($file_handle);
        $this->config('vactory_extended_seo_import.settings')
          ->set('file_data', $form_state->getValue('file_data'))
          ->set('last_imported_ids', $this->imported_ids)
          ->save();
        $this->messenger()->addMessage($this->t('Fichier chargé avec succes'), MessengerInterface::TYPE_STATUS);
      }
      else {
        $this->messenger()->addMessage($this->t('Impossible de lire le fichier'), MessengerInterface::TYPE_WARNING);
      }
    }
    else {
      $this->messenger()->addMessage($this->t('Aucun fichier CSV trouvé'), MessengerInterface::TYPE_WARNING);
    }
  }

  /**
   * Deletes imported SEO entities.
   *
   * @param int $mode
   *   self::DELETE_LAST or self::DELETE_ALL.
   *
   * @return void
   *   Nothing.
   */
  public function purge(int $mode = self::DELETE_LAST) {
    try {
      $storage_handler = $this->manager->getStorage("vactory_extended_seo");
      $ids = [];
      if ($mode === self::DELETE_LAST) {
        $ids = $this->config('vactory_extended_seo_import.settings')->get('last_imported_ids');
        $ids = $storage_handler->loadMultiple($ids);

        $storage_handler?->delete($ids);

      }
      elseif ($mode === self::DELETE_ALL) {
        $ids = $storage_handler->loadMultiple();
        $storage_handler->delete($ids);
      }
      $this->config('vactory_extended_seo_import.settings')
        ->set('file_data', NULL)
        ->set('last_imported_ids', [])
        ->save();
    }
    catch (\Exception $e) {
      $this->messenger()->addMessage($this->t('An error occurred plz check the logs'),
        MessengerInterface::TYPE_ERROR);
    }
  }

  /**
   * Submit handler of the purge buttons.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return void
   *   Nothing.
   */
  public function purgeAction(array &$form, FormStateInterface $form_state) {
    $element = $form_state->getTriggeringElement();
    $element = $element['#id'];
    if (str_contains($element, 'last')) {
      $this->purge(self::DELETE_LAST);
      $this->messenger()->addMessage(
        $this->t('Data from the last imported file were deleted !'),
        MessengerInterface::TYPE_STATUS);
    }
    else {
      $this->purge(self::DELETE_ALL);
      $this->messenger()->addMessage(
        $this->t('All Extended SEO entities were deleted !'),
        MessengerInterface::TYPE_STATUS);

    }
  }

  /**
   * Starts the batch that imports the uploaded CSV file.
   *
   * Public method already shipped: its name is kept.
   *
   * @param array $form
   *   The form.
   * @param \Drupal\Core\Form\FormStateInterface $form_state
   *   The form state.
   *
   * @return void
   *   Nothing.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function batch_form_submit($form, FormStateInterface $form_state) {
    // Get the uploaded file ID.
    $fid = $form_state->getValue('file_data')[0];
    $file = File::load($fid);
    $file_path = $file?->getFileUri();
    $batch_builder = (new BatchBuilder())
      ->setTitle(t('Processing CSV file'))
      ->setFinishCallback([$this, 'batch_finished']);

    // Split the CSV processing into smaller chunks to avoid memory issues.
    $batch_size = $form_state->getValue('batch_size') ?? 500;
    $batch = [];
    $rows = 0;
    if (($handle = fopen($file_path, "rb")) !== FALSE) {
      $header = fgetcsv($handle, 0, ';');
      // Flip the array to use the header as keys.
      $header = array_flip($header);
      while (($data = fgetcsv($handle, 1000, ";")) !== FALSE) {
        if ($rows % $batch_size === 0) {
          if (!empty($batch)) {
            $batch_builder->addOperation([$this, 'batch_process_data'], [$batch]);
          }
          $batch = [];
        }
        $batch[] = [
          'data' => $data,
          'header' => $header,
          'file_path' => $file_path,
          'file' => $form_state->getValue('file_data'),
        ];
        $rows++;
      }
      fclose($handle);
    }

    if (!empty($batch)) {
      $batch_builder->addOperation([$this, 'batch_process_data'], [$batch]);
    }

    batch_set($batch_builder->toArray());
  }

  /**
   * Batch operation: imports a chunk of rows.
   *
   * Batch callback already shipped: its name is kept.
   *
   * @param array $data
   *   The rows, each with its data, header, file and file path.
   * @param array|\ArrayAccess $context
   *   The batch context.
   *
   * @return void
   *   Nothing.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function batch_process_data($data, &$context) {
    $file_path = '';
    $file = NULL;
    // Perform your processing on the $rows array.
    foreach ($data as $row) {
      $this->rowHandler($row['data'], $row['header']);
      $file_path = $row['file_path'];
      $file = $row['file'];
    }
    // Update the progress.
    $context['results']['processed_rows'] += count($data);
    $context['results']['file_data'] = $file;
    if ($context['results']['processed_ids']) {
      $context['results']['processed_ids'] += $this->imported_ids;
    }
    else {
      $context['results']['processed_ids'] = $this->imported_ids;
    }
    $context['message'] = t('Processed @count rows from file: @file', [
      '@count' => count($data),
      '@file' => $file_path,
    ]);
  }

  /**
   * Batch finish callback: stores the imported IDs.
   *
   * Batch callback already shipped: its name is kept.
   *
   * @param bool $success
   *   Whether the batch succeeded.
   * @param array $results
   *   The batch results.
   * @param array $operations
   *   The remaining operations.
   *
   * @return void
   *   Nothing.
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps
  public function batch_finished($success, $results, $operations) {
    if ($success) {
      $this->config('vactory_extended_seo_import.settings')
        ->set('file_data', $results['file_data'])
        ->set('last_imported_ids', $results['processed_ids'])
        ->save();
      $this->messenger()->addMessage(
        $this->t('Batch processing completed. Processed @count rows.', ['@count' => $results['processed_rows']]),
        MessengerInterface::TYPE_STATUS);
    }
    else {
      $this->messenger()->addMessage($this->t('Batch processing encountered an error.'),
        MessengerInterface::TYPE_ERROR);
    }
  }

}
