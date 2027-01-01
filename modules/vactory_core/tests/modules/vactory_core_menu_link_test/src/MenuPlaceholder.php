<?php

namespace Drupal\vactory_core_menu_link_test;

use Drupal\Core\Security\TrustedCallbackInterface;

/**
 * Lazy builder of a menu, rendered as a placeholder.
 *
 * As a header block auto-placeholdered because its menu varies per user:
 * the core renders each placeholder in a fiber.
 */
class MenuPlaceholder implements TrustedCallbackInterface {

  /**
   * {@inheritdoc}
   */
  public static function trustedCallbacks() {
    return ['build'];
  }

  /**
   * Builds the menu in a template calling simplify_menu().
   *
   * @param string $menu
   *   The machine name of the menu.
   * @param string $label
   *   A label printed before the links.
   */
  public static function build(string $menu, string $label): array {
    return [
      '#type' => 'inline_template',
      '#template' => "<{{ label }}>{% for item in simplify_menu(menu).menu_tree %}[{{ item.text }}]{% endfor %}</{{ label }}>",
      '#context' => ['menu' => $menu, 'label' => $label],
    ];
  }

}
