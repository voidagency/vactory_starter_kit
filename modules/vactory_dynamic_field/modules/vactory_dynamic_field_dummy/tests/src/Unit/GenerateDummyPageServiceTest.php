<?php

namespace Drupal\Tests\vactory_dynamic_field_dummy\Unit;

use Drupal\Tests\UnitTestCase;
use Drupal\vactory_dynamic_field_dummy\Services\GenerateDummyPageService;

/**
 * Dummy content of a Dynamic Field template (Redmine #72261).
 *
 * The title of a group (g_title) is a setting of the form, not a field: the
 * dummy content of a group has no « g_title » key, in the fields as in the
 * extra fields. The extra fields kept « g_title => NULL ».
 *
 * @group vactory_dynamic_field
 */
class GenerateDummyPageServiceTest extends UnitTestCase {

  /**
   * Groups of fields and of extra fields: only their fields get content.
   */
  public function testGroupTitleIsNotContent(): void {
    $group = [
      'g_title' => 'Group',
      'title' => ['type' => 'text', 'label' => 'Title'],
      'show' => ['type' => 'checkbox', 'label' => 'Show'],
    ];
    $content = GenerateDummyPageService::prepareContent([
      'fields' => ['group_main' => $group],
      'extra_fields' => ['group_config' => $group],
      'examples' => [
        'fields' => [['group_main' => ['title' => 'Example', 'show' => 1]]],
      ],
    ]);

    $this->assertSame(['title', 'show'], array_keys($content[0]['group_main']));
    $this->assertSame('Example', $content[0]['group_main']['title']);
    $this->assertSame(['title', 'show'], array_keys($content['extra_field']['group_config']));
  }

}
