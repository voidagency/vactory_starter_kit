<?php

namespace Drupal\Tests\vactory_content_package\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\vactory_content_package\Form\DynamicFieldJsonGenerator;

/**
 * Example values of the JSON model of the Dynamic Field generator.
 *
 * Characterization of DynamicFieldJsonGenerator::getDummyData() (Redmine
 * #72981): the image example no longer names a placeholder image service.
 *
 * @group vactory_content_package
 */
class DynamicFieldJsonGeneratorDummyDataTest extends UnitTestCase {

  /**
   * Example value of each field type.
   */
  public function testDummyData(): void {
    $generator = (new \ReflectionClass(DynamicFieldJsonGenerator::class))->newInstanceWithoutConstructor();

    $this->assertSame('Duis aute irure dolor', $generator->getDummyData('text'));
    $this->assertSame('Duis aute irure dolor', $generator->getDummyData('textfield'));
    // A type equal to FALSE got the text of a text field.
    $this->assertSame('Duis aute irure dolor', $generator->getDummyData(''));
    // The checkbox value compared a boolean to 0: always FALSE.
    $this->assertFalse($generator->getDummyData('checkbox'));
    $number = $generator->getDummyData('number');
    $this->assertIsInt($number);
    $this->assertGreaterThanOrEqual(1, $number);
    $this->assertLessThanOrEqual(200, $number);
    $this->assertSame('19/08/2024', $generator->getDummyData('date'));
    $this->assertSame('https://www.example.com', $generator->getDummyData('url'));
    $this->assertSame('https://www.example.com/image.jpg', $generator->getDummyData('image'));
    $this->assertSame('https://www.w3.org/WAI/ER/tests/xhtml/testfiles/resources/pdf/dummy.pdf', $generator->getDummyData('file'));
    $this->assertSame('https://www.youtube.com/watch?v=9xwazD5SyVg', $generator->getDummyData('remote_video'));
    $this->assertStringStartsWith('Lorem ipsum dolor sit amet', $generator->getDummyData('textarea'));
    $this->assertSame('', $generator->getDummyData('webform_decoupled'));
  }

}
