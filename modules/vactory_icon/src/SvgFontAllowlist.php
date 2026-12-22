<?php

namespace Drupal\vactory_icon;

use enshrined\svgSanitize\data\AllowedAttributes;
use enshrined\svgSanitize\data\AttributeInterface;
use enshrined\svgSanitize\data\TagInterface;

/**
 * Elements and attributes an SVG font keeps when it is sanitized.
 *
 * The default lists of enshrined/svg-sanitize are made for drawings: they
 * lack the elements and attributes of an SVG font (font-face, missing-glyph,
 * horiz-adv-x, units-per-em…), which would break the glyph metrics. Only the
 * elements of an SVG font are allowed; the attributes are the default ones of
 * the library and those of an SVG font.
 */
final class SvgFontAllowlist implements TagInterface, AttributeInterface {

  /**
   * Elements of an SVG font, the only SVG an Icomoon package has.
   */
  public const TAGS = [
    'svg', 'metadata', 'json', 'title', 'desc', 'defs', 'font', 'font-face',
    'font-face-src', 'font-face-name', 'missing-glyph', 'glyph', 'hkern',
    'vkern',
  ];

  /**
   * Attributes of the SVG font elements missing from the default list.
   */
  private const FONT_ATTRIBUTES = [
    'horiz-adv-x', 'horiz-origin-x', 'horiz-origin-y', 'units-per-em',
    'descent', 'x-height', 'cap-height', 'bbox', 'underline-position',
    'underline-thickness', 'strikethrough-position',
    'strikethrough-thickness', 'overline-position', 'overline-thickness',
    'unicode-range', 'panose-1', 'stemv', 'stemh', 'widths', 'arabic-form',
    'orientation', 'u2', 'g2', 'name',
  ];

  /**
   * {@inheritdoc}
   */
  public static function getTags(): array {
    return self::TAGS;
  }

  /**
   * {@inheritdoc}
   */
  public static function getAttributes(): array {
    return array_values(array_unique(array_merge(AllowedAttributes::getAttributes(), self::FONT_ATTRIBUTES)));
  }

}
