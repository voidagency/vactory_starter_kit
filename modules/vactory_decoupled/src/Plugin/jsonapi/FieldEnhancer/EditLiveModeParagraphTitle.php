<?php

namespace Drupal\vactory_decoupled\Plugin\jsonapi\FieldEnhancer;

use Drupal\serialization\Normalizer\CacheableNormalizerInterface;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\jsonapi_extras\Plugin\ResourceFieldEnhancerBase;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\vactory_decoupled\EditLiveModeHelper;
use Shaper\Util\Context;
use Symfony\Component\DependencyInjection\ContainerInterface;

// phpcs:disable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
/**
 * Makes paragraph title editable in live mode.
 *
 * @ResourceFieldEnhancer(
 *   id = "edit_live_mode_paragraph_title",
 *   label = @Translation("Edit Live Mode Paragraph Title"),
 *   description = @Translation("Edit Live Mode Paragraph Title.")
 * )
 *
 * @deprecated in vactory_starter_kit:3.4.2 and is removed from
 *   vactory_starter_kit:3.4.3. The "Edit live" mode is removed from the Next
 *   front (core package 3.4.0); the enhancer is removed with it.
 * @see https://github.com/voidagency/vactory_starter_kit/blob/3.x/CHANGELOG.md
 */
// phpcs:enable Drupal.Commenting.Deprecated.DeprecatedWrongSeeUrlFormat
class EditLiveModeParagraphTitle extends ResourceFieldEnhancerBase implements ContainerFactoryPluginInterface {

  /**
   * Edit Live Mode Helper.
   *
   * @var \Drupal\vactory_decoupled\EditLiveModeHelper
   */
  protected EditLiveModeHelper $editLiveModeHelper;

  /**
   * {@inheritdoc}
   */
  public function __construct(
    array $configuration,
    $plugin_id,
    array $plugin_definition,
    EditLiveModeHelper $editLiveModeHelper,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
    $this->editLiveModeHelper = $editLiveModeHelper;
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    return new static(
      $configuration,
      $plugin_id,
      $plugin_definition,
      $container->get('vactory_decoupled.edit_live_mode_helper')
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function doUndoTransform($data, Context $context) {
    $object = $context['field_item_object'];
    $entity = $object->getEntity();

    if (!$entity instanceof Paragraph) {
      return $data;
    }

    if ($entity->bundle() !== 'vactory_component') {
      return $data;
    }

    // The markers depend on the dynamic field settings and on the user
    // permissions: make the response cacheable accordingly (Redmine #73228).
    $cacheability = $context->offsetExists(CacheableNormalizerInterface::SERIALIZATION_CONTEXT_CACHEABILITY)
      ? $context->offsetGet(CacheableNormalizerInterface::SERIALIZATION_CONTEXT_CACHEABILITY)
      : NULL;
    $liveModeAllowed = $this->editLiveModeHelper->checkAccess($cacheability);
    if (!$liveModeAllowed) {
      return $data;
    }

    $id = "paragraph_title|{$entity->id()}";

    return "{LiveMode id=\"{$id}\"}{$data}{/LiveMode}";
  }

  /**
   * {@inheritdoc}
   */
  protected function doTransform($value, Context $context) {
    return $value;
  }

  /**
   * {@inheritdoc}
   */
  public function getOutputJsonSchema() {
    return [
      'type' => 'string',
    ];
  }

}
