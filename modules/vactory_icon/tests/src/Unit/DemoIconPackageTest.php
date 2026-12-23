<?php

namespace Drupal\Tests\vactory_icon\Unit;

use Drupal\Tests\UnitTestCase;

/**
 * The demo Icomoon package matches the class names of the icon picker.
 *
 * The Icomoon provider lists the icons of selection.json as "icon-<name>",
 * and the sites render them with the class "icon-<name>": a package whose
 * classes have another prefix shows empty squares in the picker
 * (Redmine #73058).
 *
 * @group vactory_icon
 */
class DemoIconPackageTest extends UnitTestCase {

  /**
   * The demo Icomoon package shipped with the module.
   */
  private const PACKAGE = __DIR__ . '/../../../libraries/fontIconPicker/icomoon';

  /**
   * Every icon of the package has its "icon-" class in the stylesheet.
   */
  public function testIconsUseThePickerPrefix(): void {
    $selection = json_decode(file_get_contents(self::PACKAGE . '/selection.json'), TRUE);
    $this->assertSame('icon-', $selection['preferences']['fontPref']['prefix']);
    $stylesheet = file_get_contents(self::PACKAGE . '/style.css');
    $missing = [];
    foreach ($selection['icons'] as $icon) {
      $name = $icon['properties']['name'];
      if (!str_contains($stylesheet, '.icon-' . $name . ':before')) {
        $missing[] = $name;
      }
    }
    $this->assertNotEmpty($selection['icons']);
    $this->assertSame([], $missing);
  }

}
