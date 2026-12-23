<?php

namespace Drupal\vactory_icon_test\Plugin\VactoryIconProvider;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\vactory_icon\Attribute\VactoryIconProvider;
use Drupal\vactory_icon\Plugin\VactoryIconProvider\XmlSourceIconProvider;

/**
 * An icon provider declared by attribute.
 */
#[VactoryIconProvider(
  id: 'attribute_test_icon_provider',
  description: new TranslatableMarkup('Attribute test'),
)]
class AttributeTestIconProvider extends XmlSourceIconProvider {}
