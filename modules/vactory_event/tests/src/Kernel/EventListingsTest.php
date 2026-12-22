<?php

namespace Drupal\Tests\vactory_event\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\Tests\vactory_dynamic_field\Traits\DeclaredDependenciesTrait;
use Drupal\views\Views;

/**
 * The listing pages of the events list the published events.
 *
 * The date filter of the listing-masonry page, exposed, had ".*" as value
 * (with the "regular expression" operator): not a date, so the exposed form
 * failed its validation ("Invalid date format") and the page listed nothing,
 * whatever the theme (Redmine #72857). vactory_event_update_10001() fixes the
 * filter on the sites where it is still the shipped one.
 *
 * @group vactory_event
 */
class EventListingsTest extends KernelTestBase {

  use DeclaredDependenciesTrait;

  /**
   * The date filter of the listing-masonry display, in the view config.
   */
  private const MASONRY_DATE_FILTER = 'display.listing_masonry.display_options.filters.field_vactory_date_interval_value';

  /**
   * {@inheritdoc}
   *
   * Keys without schema remain (Redmine #71770, #1019); this test reads
   * the results of the view, not config.
   *
   * @var bool
   */
  protected $strictConfigSchema = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user'];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpProfileSite();
    // The lazy_image formatter of vactory_core, used by the displays of the
    // module, loads responsive image styles; the profile installs the module.
    $this->installWithDependencies(['responsive_image', 'node']);
    // The views of the module list in view modes installed by the profile.
    $this->installProfileConfig(['core.entity_view_mode.node.card']);
    $this->installWithDependencies(['vactory_event']);
  }

  /**
   * The page displays of the view of the events.
   */
  public static function providerListings(): array {
    return [
      'listing-one-column' => ['listing_one_column'],
      'listing-two-columns' => ['listing_two_columns'],
      'listing-three-columns' => ['listing_three_columns'],
      'listing-masonry' => ['listing_masonry'],
    ];
  }

  /**
   * The listing shows a published event, without filter chosen.
   *
   * @dataProvider providerListings
   */
  public function testListingShowsEvents(string $display): void {
    $event = $this->createEvent();

    $this->assertContains($event->id(), $this->listedIds($display), "The $display display lists the event.");
  }

  /**
   * The update fixes the shipped filter: the page lists the events again.
   */
  public function testUpdateFixesShippedFilter(): void {
    $this->setMasonryDateFilter('.*', 'regular_expression');
    $event = $this->createEvent();
    $this->assertNotContains($event->id(), $this->listedIds('listing_masonry'), 'Before the update, the page lists nothing.');

    $this->container->get('module_handler')->loadInclude('vactory_event', 'install');
    $message = (string) vactory_event_update_10001();

    $this->assertStringContainsString('fixed', $message);
    $filter = $this->config('views.view.vactory_event')->get(self::MASONRY_DATE_FILTER);
    $this->assertSame('', $filter['value']['value']);
    $this->assertSame('=', $filter['operator']);
    $this->assertContains($event->id(), $this->listedIds('listing_masonry'));
  }

  /**
   * The update leaves a filter changed by the site as it is.
   */
  public function testUpdateKeepsChangedFilter(): void {
    $this->setMasonryDateFilter('2030-01-01', '>=');

    $this->container->get('module_handler')->loadInclude('vactory_event', 'install');
    $message = (string) vactory_event_update_10001();

    $this->assertStringContainsString('left as is', $message);
    $filter = $this->config('views.view.vactory_event')->get(self::MASONRY_DATE_FILTER);
    $this->assertSame('2030-01-01', $filter['value']['value']);
    $this->assertSame('>=', $filter['operator']);
  }

  /**
   * Sets the date filter of the listing-masonry display, as a site has it.
   */
  private function setMasonryDateFilter(string $value, string $operator): void {
    $this->config('views.view.vactory_event')
      ->set(self::MASONRY_DATE_FILTER . '.value.value', $value)
      ->set(self::MASONRY_DATE_FILTER . '.operator', $operator)
      ->save();
  }

  /**
   * Creates a published event.
   */
  private function createEvent(): Node {
    $event = Node::create([
      'type' => 'vactory_event',
      'title' => 'Listed event',
      'status' => 1,
      'field_vactory_date_interval' => [
        'value' => '2030-01-10T10:00:00',
        'end_value' => '2030-01-12T18:00:00',
      ],
    ]);
    $event->save();
    return $event;
  }

  /**
   * Returns the IDs of the nodes listed by a display, without filter chosen.
   */
  private function listedIds(string $display): array {
    // A new request on the site: the view as saved, no form error of the
    // previous one (Views lists nothing after any form error).
    $this->container->get('entity_type.manager')->getStorage('view')->resetCache();
    (new FormState())->clearErrors();
    $view = Views::getView('vactory_event');
    $view->setDisplay($display);
    $view->setExposedInput([]);
    $view->execute();
    return array_map(static fn ($row) => $row->_entity->id(), $view->result);
  }

}
