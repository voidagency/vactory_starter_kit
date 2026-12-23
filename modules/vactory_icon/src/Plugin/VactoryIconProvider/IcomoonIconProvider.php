<?php

namespace Drupal\vactory_icon\Plugin\VactoryIconProvider;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\File\Exception\FileException;
use Drupal\Core\File\FileExists;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\vactory_icon\IcomoonArchive;
use Drupal\vactory_icon\IcomoonArchiveException;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_icon\Attribute\VactoryIconProvider;
use Drupal\vactory_icon\VactoryIconProviderBase;

/**
 * Iconmoon icon provider plugin definition.
 */
#[VactoryIconProvider(
  id: 'icomoon_icon_provider',
  description: new TranslatableMarkup('Icomoon'),
)]
class IcomoonIconProvider extends VactoryIconProviderBase {

  /**
   * Folder of the icon files.
   */
  private const DIRECTORY = 'public://vactory_icon';

  /**
   * {@inheritDoc}
   */
  public function settingsForm(ImmutableConfig|Config $config) {
    $form = [];
    // Check file.
    $fid = $config->get('icomoon_fid');
    $fids = [];
    if ($fid && $fid > 0 &&  ($file = File::load($fid))) {
      $fids[0] = $file->id();
    }
    $validators = [
      'FileExtension' => ['extensions' => 'zip'],
    ];
    $form['selection'] = [
      '#type' => 'managed_file',
      '#name' => 'selection',
      '#title' => t('Icons'),
      '#description' => t('Upload icomoon zip file'),
      '#upload_validators' => $validators,
      '#upload_location' => 'public://vactory_icon',
      '#required' => TRUE,
      '#default_value' => $fids,
    ];

    return $form;
  }

  /**
   * {@inheritDoc}
   */
  public function settingsFormSubmit(FormStateInterface $form_state, ImmutableConfig|Config $config) {
    // Get paths.
    $values = $form_state->getValues();
    $fid = reset($values['selection']);
    if (!$fid) {
      $config->set('icomoon_fid', 0)
        ->save();
      return;
    }

    $file = File::load($fid);
    $file_system = \Drupal::service('file_system');
    // Only the files of an Icomoon font package are kept; an archive with an
    // unsafe path or oversized files is refused and the icons in place stay.
    try {
      $archive = IcomoonArchive::read($file_system->realpath($file->getFileUri()));
    }
    catch (IcomoonArchiveException $exception) {
      \Drupal::messenger()->addError($this->t('The icon archive was refused: @reason.', ['@reason' => $exception->getMessage()]));
      return;
    }

    try {
      $this->writeIcons($archive['files']);
    }
    catch (FileException $exception) {
      \Drupal::messenger()->addError($this->t('The icons could not be written: @message', ['@message' => $exception->getMessage()]));
      return;
    }

    $config->set('icomoon_fid', $fid)
      ->save();
    // Make sure that a used file is permanent.
    if (!$file->isPermanent()) {
      $file->setPermanent();
      $file->save();
    }

    if ($archive['skipped']) {
      \Drupal::messenger()->addWarning($this->t('Files an Icomoon package does not need were ignored: @files.', [
        '@files' => implode(', ', array_slice($archive['skipped'], 0, 10)) . (count($archive['skipped']) > 10 ? ', …' : ''),
      ]));
    }
    \Drupal::messenger()->addMessage('file uploaded');
  }

  /**
   * Writes the icon files, then removes the old ones the archive replaces.
   *
   * The new files are written over the old ones first: if a write fails, the
   * icons in place are not removed.
   *
   * @param array<string, string> $files
   *   File contents keyed by path relative to public://vactory_icon.
   *
   * @throws \Drupal\Core\File\Exception\FileException
   *   When a file cannot be written.
   */
  protected function writeIcons(array $files): void {
    $file_system = \Drupal::service('file_system');
    foreach ($files as $name => $contents) {
      $directory = dirname(self::DIRECTORY . '/' . $name);
      $file_system->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
      $file_system->saveData($contents, self::DIRECTORY . '/' . $name, FileExists::Replace);
    }
    // Old fonts the new archive does not have, and files older versions of
    // this provider extracted.
    $fonts_directory = self::DIRECTORY . '/fonts';
    $old_fonts = is_dir($fonts_directory) ? $file_system->scanDirectory($fonts_directory, '/.*/') : [];
    foreach ($old_fonts as $font) {
      if (!isset($files['fonts/' . $font->filename])) {
        $file_system->delete($font->uri);
      }
    }
    foreach (['demo.html', 'Read Me.txt', 'demo-files'] as $name) {
      $file_system->deleteRecursive(self::DIRECTORY . '/' . $name);
    }
  }

  /**
   * {@inheritDoc}
   */
  public function iconPickerLibraryInfoAlter(array &$library_info) {
    $stylesheet = \Drupal::service('file_url_generator')->generateString('public://vactory_icon/style.css');
    $library_info['css']['theme'][$stylesheet] = [];
  }

  /**
   * {@inheritDoc}
   */
  public function iconPickerFormElementAlter(array &$element, ImmutableConfig|Config $config) {
    $element['#default_value'] = !empty($element['#default_value']) ? 'icon-' . $element['#default_value'] : $element['#default_value'];
    $decoded_content = $this->fetchIcons($config);
    if (isset($decoded_content['icons'])) {
      foreach ($decoded_content['icons'] as $icon) {
        $icon_name = $icon['properties']['name'];
        $element['#options']['icon-' . $icon_name] = $icon_name;
      }
    }
  }

  /**
   * {@inheritDoc}
   */
  public function fetchIcons(ImmutableConfig|Config $config) {
    $json_file = \Drupal::service('file_system')->realpath("public://vactory_icon/selection.json");
    $file_content = "";
    if ($json_file !== FALSE) {
      $file_content = file_get_contents($json_file);
    }
    return Json::decode($file_content);
  }

}
