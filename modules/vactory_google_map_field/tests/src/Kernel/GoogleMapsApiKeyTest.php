<?php

namespace Drupal\Tests\vactory_google_map_field\Kernel;

use Drupal\Core\Form\FormState;
use Drupal\Core\Render\BubbleableMetadata;
use Drupal\entity_test\Entity\EntityTest;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\vactory_google_map_field\Form\SettingsForm;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * The map widgets load Google Maps with the key of the site, and only that one.
 *
 * Until 3.4.1, the google-map-apis library carried a key written in the
 * profile (Redmine #73026). Without a key of the site, the library is empty
 * and the widgets show no map: the coordinates are entered by hand, and
 * administrators are told how to set the key.
 *
 * @group vactory_google_map_field
 */
#[RunTestsInSeparateProcesses]
class GoogleMapsApiKeyTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $usesSuperUserAccessPolicy = FALSE;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'dblog',
    'user',
    'field',
    'entity_test',
    'geofield',
    'vactory_google_map_field',
    'vactory_content_localizer',
    'vactory_locator',
  ];

  /**
   * Format of a Google API key.
   */
  private const GOOGLE_KEY = '/AIza[0-9A-Za-z_-]{35}/';

  /**
   * Library loading Google Maps.
   */
  private const MAPS_LIBRARY = 'vactory_google_map_field/google-map-apis';

  /**
   * Field name => widget of the field.
   */
  private const WIDGETS = [
    'field_map' => 'vactory_google_map_field_default',
    'field_position' => 'content_localizer_maps_field',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('entity_test');
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['vactory_google_map_field']);
    $types = ['field_map' => 'vactory_google_map_field', 'field_position' => 'geofield'];
    $form_display = $this->container->get('entity_display.repository')->getFormDisplay('entity_test', 'entity_test');
    foreach (self::WIDGETS as $field_name => $widget) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'entity_test',
        'type' => $types[$field_name],
      ])->save();
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => 'entity_test',
        'bundle' => 'entity_test',
      ])->save();
      $form_display->setComponent($field_name, ['type' => $widget]);
    }
    $form_display->save();
  }

  /**
   * Sets the key of the site.
   */
  private function setKey(string $key): void {
    $this->config('vactory_google_map_field.settings')->set('map_api_key', $key)->save();
  }

  /**
   * Returns the definition of the library loading Google Maps.
   */
  private function mapsLibrary(): array {
    [$extension, $name] = explode('/', self::MAPS_LIBRARY);
    return $this->container->get('library.discovery')->getLibraryByName($extension, $name);
  }

  /**
   * Builds the form of an entity_test entity, as the entity form route does.
   *
   * @return array
   *   The rendered HTML and the libraries attached to the page.
   */
  private function entityForm(): array {
    $form = $this->container->get('entity.form_builder')->getForm(EntityTest::create(), 'default');
    $html = (string) $this->container->get('renderer')->renderInIsolation($form);
    $libraries = BubbleableMetadata::createFromRenderArray($form)->getAttachments()['library'] ?? [];
    return [$html, $libraries];
  }

  /**
   * Without a key of the site, the library carries no key and no script.
   */
  public function testLibraryWithoutKey(): void {
    $this->setKey('');
    $library = $this->mapsLibrary();
    $this->assertSame(0, preg_match(self::GOOGLE_KEY, serialize($library)), 'A Google key of the profile is in the library.');
    $this->assertSame([], $library['js']);
  }

  /**
   * The library loads Google Maps with the key of the site, updated on save.
   */
  public function testLibraryWithKey(): void {
    $this->setKey('site-key');
    $js = $this->mapsLibrary()['js'];
    $this->assertCount(1, $js);
    $this->assertSame('external', $js[0]['type']);
    $this->assertSame('//maps.googleapis.com/maps/api/js?libraries=places&key=site-key', $js[0]['data']);

    // Library definitions are cached: a new key is used on the next request,
    // without a cache rebuild.
    $discovery = $this->container->get('library.discovery');
    $discovery->destruct();
    $discovery->reset();
    $this->assertStringEndsWith('&key=site-key', $this->mapsLibrary()['js'][0]['data']);
    $this->setKey('new-key');
    $discovery->destruct();
    $discovery->reset();
    $this->assertStringEndsWith('&key=new-key', $this->mapsLibrary()['js'][0]['data']);
  }

  /**
   * Without a key of its own, the library uses the key of the locator.
   *
   * The locator entity form uses the widget; its key is entered in the
   * locator settings.
   */
  public function testLocatorKeyFallback(): void {
    $this->setKey('');
    $locator = $this->config('vactory_locator.settings');
    $locator->set('map_api_key', 'locator-key')->save();
    $this->assertStringEndsWith('&key=locator-key', $this->mapsLibrary()['js'][0]['data']);

    // Saving the locator key is used on the next request.
    $discovery = $this->container->get('library.discovery');
    $discovery->destruct();
    $discovery->reset();
    $locator->set('map_api_key', 'new-locator-key')->save();
    $discovery->destruct();
    $discovery->reset();
    $this->assertStringEndsWith('&key=new-locator-key', $this->mapsLibrary()['js'][0]['data']);

    // The key of the module comes first.
    $discovery->destruct();
    $discovery->reset();
    $this->setKey('site-key');
    $discovery->destruct();
    $discovery->reset();
    $this->assertStringEndsWith('&key=site-key', $this->mapsLibrary()['js'][0]['data']);
  }

  /**
   * On a site where the module is installed, the update creates the settings.
   *
   * A key already set (settings.php or drush) is kept.
   */
  public function testUpdateCreatesSettings(): void {
    $this->container->get('module_handler')->loadInclude('vactory_google_map_field', 'install');
    $this->config('vactory_google_map_field.settings')->delete();
    vactory_google_map_field_update_10001();
    $config = $this->config('vactory_google_map_field.settings');
    $this->assertFalse($config->isNew());
    $this->assertSame('', $config->get('map_api_key'));

    $config->set('map_api_key', 'site-key')->save();
    vactory_google_map_field_update_10001();
    $this->assertSame('site-key', $this->config('vactory_google_map_field.settings')->get('map_api_key'));
  }

  /**
   * With a key, the widgets show the map.
   */
  public function testWidgetsWithKey(): void {
    $this->setKey('site-key');
    $this->setUpCurrentUser([], ['administer entity_test content']);
    [$html, $libraries] = $this->entityForm();
    $this->assertContains(self::MAPS_LIBRARY, $libraries);
    $this->assertContains('vactory_google_map_field/google-map-field-widget-renderer', $libraries);
    $this->assertContains('vactory_content_localizer/google-map-field-widget-renderer', $libraries);
    $this->assertStringContainsString('google-map-field-preview', $html);
    $this->assertStringContainsString('Set Map', $html);
  }

  /**
   * Without a key, no map; editors can still enter the coordinates.
   */
  public function testWidgetsWithoutKeyEditor(): void {
    $this->setKey('');
    $this->setUpCurrentUser([], ['administer entity_test content']);
    [$html, $libraries] = $this->entityForm();
    $this->assertSame(0, preg_match(self::GOOGLE_KEY, $html), 'A Google key is sent to the browser.');
    $this->assertNotContains(self::MAPS_LIBRARY, $libraries);
    $this->assertNotContains('vactory_google_map_field/google-map-field-widget-renderer', $libraries);
    $this->assertNotContains('vactory_content_localizer/google-map-field-widget-renderer', $libraries);
    $this->assertStringNotContainsString('google-map-field-preview', $html);
    $this->assertStringNotContainsString('Set Map', $html);
    $this->assertStringNotContainsString('Google Maps API key', $html);
    $this->assertStringContainsString('field_map[0][lat]', $html);
    $this->assertStringContainsString('field_position[0][value][lat]', $html);
    // Two map widgets on the form, one line in the log.
    $logged = $this->container->get('database')->select('watchdog')
      ->condition('type', 'vactory_google_map_field')
      ->countQuery()->execute()->fetchField();
    $this->assertEquals(1, $logged);
  }

  /**
   * Without a key, administrators are told how to set it, once per widget.
   */
  public function testWidgetsWithoutKeyAdministrator(): void {
    $this->setKey('');
    $this->setUpCurrentUser([], ['administer entity_test content', 'administer site configuration']);
    [$html] = $this->entityForm();
    $this->assertSame(2, substr_count($html, 'no Google Maps API key is set for the site'));
    $this->assertStringContainsString('/admin/config/system/vactory-google-map-field', $html);
  }

  /**
   * Route of the settings form.
   */
  private const FORM_ROUTE = 'vactory_google_map_field.settings_form';

  /**
   * The key saved by the settings form is used by the library.
   */
  public function testSettingsFormSavesKey(): void {
    $this->setUpCurrentUser([], ['administer site configuration']);
    $form_state = (new FormState())->setValues(['map_api_key' => 'form-key']);
    $this->container->get('form_builder')->submitForm(SettingsForm::class, $form_state);
    $this->assertSame([], $form_state->getErrors());
    $this->assertSame('form-key', $this->config('vactory_google_map_field.settings')->get('map_api_key'));
    $this->assertStringEndsWith('&key=form-key', $this->mapsLibrary()['js'][0]['data']);
  }

  /**
   * A key set in settings.php wins over the saved one; the form says so.
   */
  public function testSettingsPhpOverride(): void {
    $this->setKey('saved-key');
    $GLOBALS['config']['vactory_google_map_field.settings']['map_api_key'] = 'settings-key';
    $this->container->get('config.factory')->reset();
    try {
      $this->assertStringEndsWith('&key=settings-key', $this->mapsLibrary()['js'][0]['data']);

      $this->setUpCurrentUser([], ['administer site configuration']);
      $form = $this->container->get('form_builder')->getForm(SettingsForm::class);
      $html = (string) $this->container->get('renderer')->renderInIsolation($form);
      // The field shows the saved value, and says it is not the one in use.
      $this->assertStringContainsString('value="saved-key"', $html);
      $this->assertStringContainsString('set in settings.php and takes precedence', $html);
      $this->assertStringContainsString('These values are overridden', $html);
      $this->assertStringNotContainsString('settings-key', $html);
    }
    finally {
      unset($GLOBALS['config']['vactory_google_map_field.settings']);
    }
  }

  /**
   * The settings form is for site administrators only.
   */
  public function testSettingsFormAccess(): void {
    $access = $this->container->get('access_manager');
    $editor = $this->createUser(['administer entity_test content']);
    $this->assertFalse($access->checkNamedRoute(self::FORM_ROUTE, [], $editor));
    $admin = $this->createUser(['administer site configuration']);
    $this->assertTrue($access->checkNamedRoute(self::FORM_ROUTE, [], $admin));
  }

}
