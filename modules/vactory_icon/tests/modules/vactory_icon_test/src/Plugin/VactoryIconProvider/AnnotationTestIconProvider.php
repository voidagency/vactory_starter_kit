<?php

namespace Drupal\vactory_icon_test\Plugin\VactoryIconProvider;

use Drupal\vactory_icon\Plugin\VactoryIconProvider\XmlSourceIconProvider;

/**
 * An icon provider declared by annotation, as a project may still do.
 *
 * @VactoryIconProvider(
 *   id="annotation_test_icon_provider",
 *   description=@Translation("Annotation test")
 * )
 */
class AnnotationTestIconProvider extends XmlSourceIconProvider {}
