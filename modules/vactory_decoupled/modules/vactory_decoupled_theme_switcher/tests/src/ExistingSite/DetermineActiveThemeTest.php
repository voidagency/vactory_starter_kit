<?php

namespace Drupal\Tests\vactory_decoupled_theme_switcher\ExistingSite;

use Drupal\Core\Routing\RouteMatch;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Symfony\Component\Routing\Route;

/**
 * Theme negotiation used for the theme extra field of a node.
 *
 * @group vactory_decoupled_theme_switcher
 */
class DetermineActiveThemeTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_decoupled_theme_switcher'];

  /**
   * Without a matching rule, the theme of a node is "default".
   */
  public function testNodeWithoutRuleGetsDefaultTheme(): void {
    $node = $this->createNode([
      'type' => 'vactory_page',
      'title' => 'Theme switcher test',
    ]);
    $parameters = ['node' => $node];
    $raw = ['node' => $node->id()];
    $route_match = new RouteMatch('entity.node.canonical', new Route('/node/{node}'), $parameters, $raw);

    $theme = determine_active_theme(['theme.negotiator.theme_switcher_negotiator'], $route_match);

    $this->assertSame('default', $theme);
  }

}
