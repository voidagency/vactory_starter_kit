<?php

namespace Drupal\Tests\vactory_locator\ExistingSite;

use Drupal\Component\Serialization\Json;
use Drupal\taxonomy\Entity\Term;
use Drupal\Tests\vactory_core\Functional\VactoryExistingSiteBase;
use Drupal\vactory_locator\Entity\LocatorEntity;

/**
 * Marker size of a category in the JSON listings of the locator.
 *
 * Until 3.4.1, the height of the marker was sent as its width and the
 * reverse (Redmine #72856).
 *
 * @group vactory_locator
 */
class LocatorListingMarkerSizeTest extends VactoryExistingSiteBase {

  /**
   * {@inheritdoc}
   */
  protected array $modulesToInstall = ['vactory_locator'];

  /**
   * Each listing sends the width and the height of the category marker.
   */
  public function testMarkerSize(): void {
    $name = 'Agence test marqueur ' . $this->randomMachineName();
    $category = Term::create([
      'vid' => 'locator_category',
      'name' => 'Catégorie test marqueur',
      'field_locator_marker_width' => 30,
      'field_locator_marker_height' => 50,
    ]);
    $category->save();
    $this->markEntityForCleanup($category);
    $locator = LocatorEntity::create([
      'type' => 'vactory_locator',
      'name' => $name,
      'status' => 1,
      'field_locator_category' => $category->id(),
      'field_locator_info' => ['lat' => '33.5', 'lon' => '-7.6'],
    ]);
    $locator->save();
    $this->markEntityForCleanup($locator);

    // The listings need "access content" (Redmine #73027); an administrator
    // has it on every site.
    $user = $this->createUser();
    $user->addRole('administrator');
    $user->save();
    $this->drupalLogin($user);
    foreach (['/vactory/locator/list/all', '/vactory/locator/agence/all'] as $path) {
      $this->drupalGet($path, ['query' => ['_format' => 'json']]);
      $this->assertSession()->statusCodeEquals(200);
      $results = Json::decode($this->getSession()->getPage()->getContent())['results'] ?? [];
      $items = array_values(array_filter($results, fn(array $item): bool => ($item['name'] ?? '') === $name));
      $this->assertCount(1, $items, $path);
      $marker = $items[0]['field_locator_category_infos']['marker'];
      $this->assertEquals(30, $marker['marker_width'], $path);
      $this->assertEquals(50, $marker['marker_height'], $path);
    }
  }

}
